<?php

namespace App\Services\Host;

use App\Exceptions\ApiException;
use App\Models\Reservation;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Models\Staff;
use App\Models\WaitlistEntry;
use App\Services\AuditLogger;
use App\Services\Orders\OrderService;
use App\Services\Service\ReservationService;
use App\Support\AuditEvents;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The host stand: who is expected, who has arrived, who is waiting, which tables are free, and putting guests at tables.
 * Reservations are the same rows the Banquets & reservations screen uses (and the Back Office's online bookings once synced),
 * so seating from here opens a normal order on the table and the booking follows it to completed when the bill is paid.
 */
class HostService
{
    public function __construct(private readonly ReservationService $reservations) {}

    public static function tz(): string
    {
        return (string) (config('pos.reports.timezone') ?: config('app.timezone'));
    }

    /** @return array<string, mixed> */
    public function board(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $cfg = config('pos.host');
        $local = $now->copy()->setTimezone(self::tz());                                  // "today" and clock times are the venue's, stored times are UTC
        $day = [$local->copy()->startOfDay()->utc(), $local->copy()->endOfDay()->utc()];
        $busy = $this->busyTables();
        $labels = RestaurantTable::pluck('label', 'id');

        $res = Reservation::where('kind', 'reservation')->whereBetween('starts_at', $day)->orderBy('starts_at')->get();
        $expected = $res->whereIn('status', ['booked', 'requested'])->map(fn (Reservation $r) => $this->card($r, $now, $labels))->values();
        $seated = $res->where('status', 'seated')->map(fn (Reservation $r) => $this->card($r, $now, $labels))->values();
        $closed = $res->whereIn('status', ['canceled', 'no_show'])->map(fn (Reservation $r) => $this->card($r, $now, $labels))->values();

        $wait = WaitlistEntry::where('status', 'waiting')->orderBy('joined_at')->get()->map(fn (WaitlistEntry $w) => [
            'id' => $w->id, 'name' => $w->name, 'phone' => $w->phone, 'party_size' => (int) $w->party_size, 'notes' => $w->notes, 'quoted_minutes' => $w->quoted_minutes,
            'waited_minutes' => max(0, (int) $w->joined_at->diffInMinutes($now)), 'over_quote' => $w->quoted_minutes !== null && $w->joined_at->diffInMinutes($now) > $w->quoted_minutes,
        ])->values();

        $walked = WaitlistEntry::where('status', 'seated')->whereNotNull('order_id')->whereBetween('closed_at', $day)->get()->map(function (WaitlistEntry $w) use ($labels) {
            $tids = \App\Services\Orders\OrderTables::ids(new \App\Models\Order(['id' => $w->order_id]));

            return ['id' => 'w'.$w->id, 'name' => $w->name, 'guests' => (int) $w->party_size, 'at' => $w->closed_at->copy()->setTimezone(self::tz())->format('H:i'), 'order_id' => $w->order_id, 'walk_in' => true,
                'tables' => collect($tids)->map(fn ($id) => ['id' => $id, 'label' => $labels[$id] ?? '?'])->values()];
        })->values();
        $live = DB::table('orders')->whereIn('id', $walked->pluck('order_id')->merge($seated->pluck('order_id'))->filter()->all())->whereIn('status', \App\Models\Order::LIVE)->pluck('id')->all();
        $seated = $seated->map(fn ($c) => $c + ['can_move' => in_array($c['order_id'], $live, true)])->values();
        $walked = $walked->map(fn ($c) => $c + ['can_move' => in_array($c['order_id'], $live, true)])->values();

        $soon = $now->copy()->addMinutes((int) $cfg['reserved_ahead_minutes']);
        $reservedSoon = [];
        foreach ($res->where('status', 'booked') as $r) {
            if ($r->starts_at->lte($soon)) {
                foreach ($r->table_ids ?? [] as $id) {
                    $reservedSoon[(int) $id] = ['name' => $r->customer_name, 'at' => $r->starts_at->copy()->setTimezone(self::tz())->format('H:i'), 'guests' => $r->guests];
                }
            }
        }
        $byS = RestaurantTable::all()->groupBy('section_id');
        $sections = Section::orderBy('sort_order')->get()->map(fn (Section $s) => [
            'id' => $s->id, 'name' => $s->name,
            'tables' => ($byS[$s->id] ?? collect())->map(fn (RestaurantTable $t) => [
                'id' => $t->id, 'label' => $t->label, 'seats' => (int) $t->seats, 'shape' => $t->shape, 'x' => (float) $t->pos_x, 'y' => (float) $t->pos_y,
                'state' => isset($busy[$t->id]) ? 'occupied' : (isset($reservedSoon[$t->id]) ? 'reserved' : 'free'),
                'minutes' => $busy[$t->id]['minutes'] ?? null, 'reserved_for' => $reservedSoon[$t->id] ?? null,
            ])->values(),
        ])->values();
        $free = $sections->flatMap(fn ($s) => $s['tables'])->where('state', 'free');

        return ['ok' => true, 'now' => $now->toIso8601String(), 'expected' => $expected, 'seated' => $seated, 'closed' => $closed, 'seated_walkins' => $walked, 'waitlist' => $wait, 'sections' => $sections,
            'summary' => ['expected_parties' => $expected->count(), 'expected_covers' => (int) $expected->sum('guests'), 'arrived' => $expected->where('arrived', true)->count(), 'late' => $expected->where('state', 'late')->count(),
                'waiting_parties' => $wait->count(), 'waiting_covers' => (int) $wait->sum('party_size'), 'free_tables' => $free->count(), 'free_seats' => (int) $free->sum('seats'), 'seated_parties' => $seated->count()],
            'quote_minutes' => $this->quote($wait->count())];
    }

    /** @return array<string, mixed> */
    private function card(Reservation $r, CarbonInterface $now, $labels): array
    {
        $late = (int) config('pos.host.late_after_minutes');
        $minsTo = (int) $now->diffInMinutes($r->starts_at, false);
        $state = match (true) {
            $r->status === 'requested' => 'pending',
            $r->status === 'canceled' => 'canceled',
            $r->status === 'no_show' => 'no_show',
            $r->status === 'seated' => 'seated',
            $r->arrived_at !== null => 'arrived',
            $minsTo < -$late => 'late',
            $minsTo <= (int) config('pos.host.arrival_window_minutes') => 'due',
            default => 'expected',
        };

        return ['id' => $r->id, 'number' => $r->external_number, 'name' => $r->customer_name, 'phone' => $r->phone, 'guests' => (int) $r->guests, 'at' => $r->starts_at->copy()->setTimezone(self::tz())->format('H:i'), 'starts_at' => $r->starts_at->toIso8601String(),
            'minutes_to' => $minsTo, 'state' => $state, 'arrived' => $r->arrived_at !== null, 'arrived_at' => $r->arrived_at?->copy()->setTimezone(self::tz())->format('H:i'), 'source' => $r->source, 'comments' => $r->comments,
            'tables' => collect($r->table_ids ?? [])->map(fn ($id) => ['id' => (int) $id, 'label' => $labels[$id] ?? '?'])->values(), 'order_id' => $r->order_id, 'prepaid' => (float) $r->prepaid, 'deposit_status' => $r->deposit_status, 'deposit_asked' => $r->deposit_asked !== null ? (float) $r->deposit_asked : null,
            'deposit_due_at' => $r->deposit_due_at?->copy()->setTimezone(self::tz())->format('d M H:i')];
    }

    /** @return array<int, array{minutes: int}> tables that hold an open order right now */
    private function busyTables(): array
    {
        $out = [];
        foreach (DB::table('order_tables')->join('orders', 'orders.id', '=', 'order_tables.order_id')->whereNotNull('order_tables.active_key')->get(['order_tables.table_id', 'orders.opened_at as created_at']) as $row) {
            $out[(int) $row->table_id] = ['minutes' => max(0, (int) \Illuminate\Support\Carbon::parse($row->created_at)->diffInMinutes(now()))];
        }

        return $out;
    }

    /** A rough wait to tell the next walk-in: each party already waiting adds a step. */
    public function quote(int $waitingAhead): int
    {
        return (int) (ceil((($waitingAhead + 1) * (int) config('pos.host.wait_minutes_per_party')) / 5) * 5);
    }

    // ------------------------------------------------------------------ reservations

    public function arrive(Staff $staff, Reservation $r): Reservation
    {
        return DB::transaction(function () use ($staff, $r) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if ($r->status === 'requested') {
                throw new ApiException('This online request is waiting for the Back Office to confirm it.', 'RESERVATION_PENDING', 409);
            }
            if ($r->status !== 'booked') {
                throw new ApiException('This booking is already '.$r->status.'.', 'RESERVATION_LOCKED', 409);
            }
            if ($r->arrived_at) {
                return $r;                                                      // a repeat tap
            }
            $r->update(['arrived_at' => now()]);
            AuditLogger::log(AuditEvents::RESERVATION_ARRIVED, null, ['reservation_id' => $r->id, 'guests' => $r->guests], null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

            return $r;
        });
    }

    /** Puts the party at one or more free tables and opens the order. @param list<int> $tableIds */
    public function seat(Staff $staff, Reservation $r, array $tableIds): Reservation
    {
        $ids = collect($tableIds)->map(fn ($i) => (int) $i)->filter()->unique()->values();

        return DB::transaction(function () use ($staff, $r, $ids) {
            // Lock and re-check first, so a booking that was canceled or seated meanwhile is never modified.
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, ['booked', 'requested'], true)) {
                throw new ApiException('This booking is already '.$r->status.'.', 'RESERVATION_LOCKED', 409);
            }
            if ($r->status === 'requested' && ! config('pos.host.seat_pending_requests')) {
                throw new ApiException('This online request is waiting for the Back Office to confirm it.', 'RESERVATION_PENDING', 409);
            }
            if ($ids->isNotEmpty()) {
                $this->assertTablesFree($ids->all(), $r->id);
                $r->update(['table_ids' => $ids->all()]);
            } elseif (empty($r->table_ids)) {
                throw new ApiException('Choose a table for this party.', 'TABLE_REQUIRED', 422);
            } else {
                $this->assertTablesFree($r->table_ids, $r->id);
            }
            if ($r->status === 'requested') {
                $r->update(['status' => 'booked']);
            }
            if (! $r->arrived_at) {
                $r->update(['arrived_at' => now()]);
            }

            return $this->reservations->seat($staff, $r->refresh());
        });
    }

    public function noShow(Staff $staff, Reservation $r, ?string $reason = null): Reservation
    {
        return DB::transaction(function () use ($staff, $r, $reason) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, ['booked', 'requested'], true)) {
                throw new ApiException('This booking is already '.$r->status.'.', 'RESERVATION_LOCKED', 409);
            }
            if ($r->starts_at->gt(now())) {
                throw new ApiException('A booking cannot be a no-show before its time.', 'TOO_EARLY', 409);
            }
            if (\App\Services\Service\DepositService::balanceCents($r->id) > 0 && mb_strlen(trim((string) $reason)) < 3) {
                throw new ApiException('A deposit is held for this booking. A reason is required.', 'REASON_REQUIRED', 422);
            }
            $r->update(['status' => 'no_show', 'cancel_reason' => $reason ? mb_substr(trim($reason), 0, 250) : 'No-show']);
            AuditLogger::log(AuditEvents::RESERVATION_NO_SHOW, null, ['reservation_id' => $r->id, 'reason' => $reason], null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

            return $r;
        });
    }

    /**
     * A seated party changes its mind: moves their open order to other free table(s). The reservation (if any) follows.
     *
     * @param  list<int>  $tableIds
     */
    public function moveSeated(Staff $staff, \App\Models\Order $order, array $tableIds): \App\Models\Order
    {
        $ids = collect($tableIds)->map(fn ($i) => (int) $i)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            throw new ApiException('Choose the table to move them to.', 'TABLE_REQUIRED', 422);
        }

        return DB::transaction(function () use ($staff, $order, $ids) {
            $order = \App\Models\Order::lockForUpdate()->findOrFail($order->id);
            if (! $order->isLive() || $order->order_type !== 'table') {
                throw new ApiException('Only a table with an open order can be moved.', 'BAD_STATE', 409);
            }
            if ($order->status === 'guest_bill_printed' || \App\Models\GuestBill::where('order_id', $order->id)->where('status', 'active')->exists()) {
                throw new ApiException('A guest bill is printed for this order. Void it first, then move the guests.', 'GUEST_BILL_PRINTED', 409);
            }
            $from = \App\Services\Orders\OrderTables::ids($order);
            if ($from === $ids->all()) {
                throw new ApiException('They are already at that table.', 'BAD_REQUEST', 422);
            }
            \App\Services\Orders\OrderTables::assign($order, $ids->all());   // throws TABLE_TAKEN when another order holds one
            Reservation::where('order_id', $order->id)->whereIn('status', ['seated'])->get()->each(fn (Reservation $r) => $r->update(['table_ids' => $ids->all()]));
            AuditLogger::log(AuditEvents::ORDER_TRANSFERRED, $order->id, ['type' => 'host_move', 'from_tables' => $from, 'to_tables' => $ids->all()], null, $staff->id, ['entity_type' => 'order', 'entity_id' => $order->id]);

            return $order->refresh();
        });
    }

    /** @param list<int> $ids */
    private function assertTablesFree(array $ids, ?int $exceptReservation): void
    {
        if (RestaurantTable::whereIn('id', $ids)->count() !== count($ids)) {
            throw new ApiException('One of the chosen tables does not exist.', 'BAD_VALUE', 422);
        }
        $busy = array_intersect($ids, array_keys($this->busyTables()));
        if ($busy) {
            $l = RestaurantTable::whereIn('id', $busy)->pluck('label')->implode(', ');
            throw new ApiException("Table $l already has an order open.", 'TABLE_BUSY', 409);
        }
    }

    // ------------------------------------------------------------------ waitlist (walk-ins)

    /** @param array<string, mixed> $in */
    public function addWalkIn(Staff $staff, array $in): WaitlistEntry
    {
        $name = trim((string) ($in['name'] ?? ''));
        $party = (int) ($in['party_size'] ?? 0);
        if ($name === '' || $party < 1 || $party > 100) {
            throw new ApiException('A name and a party size of 1 to 100 are needed.', 'BAD_VALUE', 422);
        }
        $waiting = WaitlistEntry::where('status', 'waiting')->count();
        $w = WaitlistEntry::create(['name' => mb_substr($name, 0, 80), 'phone' => isset($in['phone']) ? mb_substr(trim((string) $in['phone']), 0, 30) : null, 'party_size' => $party,
            'quoted_minutes' => isset($in['quoted_minutes']) && $in['quoted_minutes'] !== '' ? max(0, min(600, (int) $in['quoted_minutes'])) : $this->quote($waiting),
            'notes' => isset($in['notes']) ? mb_substr(trim((string) $in['notes']), 0, 250) : null, 'status' => 'waiting', 'joined_at' => now(), 'created_by_staff_id' => $staff->id]);
        AuditLogger::log(AuditEvents::WAITLIST_CHANGED, null, ['entry_id' => $w->id, 'change' => 'added', 'party' => $party], null, $staff->id, ['entity_type' => 'waitlist', 'entity_id' => $w->id]);

        return $w;
    }

    /** @param list<int> $tableIds */
    public function seatWalkIn(Staff $staff, WaitlistEntry $w, array $tableIds): WaitlistEntry
    {
        $ids = collect($tableIds)->map(fn ($i) => (int) $i)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            throw new ApiException('Choose a table for this party.', 'TABLE_REQUIRED', 422);
        }

        return DB::transaction(function () use ($staff, $w, $ids) {
            $w = WaitlistEntry::lockForUpdate()->findOrFail($w->id);
            if ($w->status !== 'waiting') {
                throw new ApiException('This party is no longer waiting.', 'WAITLIST_CLOSED', 409);
            }
            $this->assertTablesFree($ids->all(), null);
            $order = app(OrderService::class)->openTable($staff, (int) $ids->first(), (int) $w->party_size, $ids->slice(1)->values()->all());
            $w->update(['status' => 'seated', 'closed_at' => now(), 'order_id' => $order->id]);
            AuditLogger::log(AuditEvents::WAITLIST_CHANGED, $order->id, ['entry_id' => $w->id, 'change' => 'seated', 'tables' => $ids->all()], null, $staff->id, ['entity_type' => 'waitlist', 'entity_id' => $w->id]);

            return $w;
        });
    }

    public function dropWalkIn(Staff $staff, WaitlistEntry $w, ?string $reason): WaitlistEntry
    {
        if ($w->status !== 'waiting') {
            throw new ApiException('This party is no longer waiting.', 'WAITLIST_CLOSED', 409);
        }
        $w->update(['status' => 'left', 'closed_at' => now(), 'left_reason' => $reason ? mb_substr(trim($reason), 0, 120) : null]);
        AuditLogger::log(AuditEvents::WAITLIST_CHANGED, null, ['entry_id' => $w->id, 'change' => 'left', 'reason' => $reason], null, $staff->id, ['entity_type' => 'waitlist', 'entity_id' => $w->id]);

        return $w;
    }
}
