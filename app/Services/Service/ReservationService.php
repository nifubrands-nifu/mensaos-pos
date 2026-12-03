<?php

namespace App\Services\Service;

use App\Exceptions\ApiException;
use App\Models\BanquetMenu;
use App\Models\Company;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\RestaurantTable;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Orders\OrderService;
use App\Services\Orders\TotalsService;
use App\Support\AuditEvents;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Banquets and reservations. A booking sets rooms/tables aside for a time window; two live bookings may not hold the
 * same table at overlapping times. The status line on the list is derived from the clock, never stored:
 * Late (start passed, nobody seated), Time to set the table, Time is running out (seated party near the end), Active.
 */
class ReservationService
{
    /** @param array<string, mixed> $in kind, starts_at, duration_minutes?, table_ids?, guests, customer_name, phone?, comments?, prepaid? */
    public function create(Staff $staff, array $in): Reservation
    {
        $r = new Reservation($this->clean($in) + ['status' => 'booked', 'created_by_staff_id' => $staff->id]);
        $this->assertFree($r, null);
        $r->save();
        AuditLogger::log(AuditEvents::RESERVATION_CREATED, null, ['reservation_id' => $r->id, 'kind' => $r->kind, 'starts_at' => $r->starts_at->toIso8601String(), 'guests' => $r->guests],
            null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

        return $r;
    }

    public function update(Staff $staff, Reservation $r, array $in): Reservation
    {
        if (! in_array($r->status, ['booked'], true)) {
            throw new ApiException('Only a booking that has not been seated or canceled can be changed.', 'RESERVATION_LOCKED', 409);
        }
        $before = $r->only(['starts_at', 'guests', 'table_ids', 'customer_name']);
        $r->fill($this->clean($in + $r->only(['kind', 'starts_at', 'duration_minutes', 'table_ids', 'guests', 'customer_name', 'phone', 'comments', 'company_id'])));
        $this->assertFree($r, $r->id);
        $r->save();
        AuditLogger::log(AuditEvents::RESERVATION_CHANGED, null, ['reservation_id' => $r->id], null, $staff->id, [
            'entity_type' => 'reservation', 'entity_id' => $r->id, 'before' => $before, 'after' => $r->only(['starts_at', 'guests', 'table_ids', 'customer_name']),
        ]);

        return $r;
    }

    /** The reasons offered when a booking is canceled. */
    public const CANCEL_REASONS = ['no_show' => "Guest didn't show up", 'by_guest' => 'Canceled by guest', 'other' => 'Other'];

    /** A booking closed or canceled by mistake goes back to active (if its tables are still free). */
    public function restore(Staff $staff, Reservation $r): Reservation
    {
        return DB::transaction(function () use ($staff, $r) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, ['canceled', 'no_show'], true)) {
                throw new ApiException('Only a canceled booking or a no-show can be restored.', 'RESERVATION_LOCKED', 409);
            }
            $r->status = 'booked';
            $this->assertFree($r, $r->id);
            $r->forceFill(['status' => 'booked', 'cancel_reason' => null])->save();
            AuditLogger::log(AuditEvents::RESERVATION_CHANGED, null, ['reservation_id' => $r->id, 'restored' => true], null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

            return $r;
        });
    }

    /** Banquet started (the guests have arrived) or, with $on false, started by mistake. */
    public function banquetStart(Staff $staff, Reservation $r, bool $on): Reservation
    {
        return DB::transaction(function () use ($staff, $r, $on) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if ($r->kind !== 'banquet') {
                throw new ApiException('Only a banquet can be started.', 'BAD_STATE', 409);
            }
            if (! in_array($r->status, ['booked', 'seated'], true)) {
                throw new ApiException('This banquet is already '.$r->status.'.', 'RESERVATION_LOCKED', 409);
            }
            $r->forceFill(['started_at' => $on ? ($r->started_at ?? now()) : null])->save();
            AuditLogger::log(AuditEvents::RESERVATION_CHANGED, null, ['reservation_id' => $r->id, 'banquet_started' => $on], null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

            return $r;
        });
    }

    public function cancel(Staff $staff, Reservation $r, ?string $reason): Reservation
    {
        return DB::transaction(fn () => $this->cancelLocked($staff, Reservation::lockForUpdate()->findOrFail($r->id), $reason));
    }

    private function cancelLocked(Staff $staff, Reservation $r, ?string $reason): Reservation
    {
        if (! in_array($r->status, ['booked'], true)) {
            throw new ApiException('This booking is already '.$r->status.'.', 'RESERVATION_LOCKED', 409);
        }
        if (DepositService::balanceCents($r->id) > 0 && mb_strlen(trim((string) $reason)) < 3) {
            throw new ApiException('A deposit is held for this booking. A reason is required; the deposit can then be refunded.', 'REASON_REQUIRED', 422);
        }
        $r->update(['status' => 'canceled', 'cancel_reason' => $reason ? mb_substr(trim($reason), 0, 250) : null]);
        AuditLogger::log(AuditEvents::RESERVATION_CANCELED, null, ['reservation_id' => $r->id, 'reason' => $reason, 'deposit_held' => TotalsService::fmt(DepositService::balanceCents($r->id))],
            null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

        return $r;
    }

    /** The party has arrived: opens an order on the first table set aside (or a tab for a table-less banquet). */
    public function seat(Staff $staff, Reservation $r): Reservation
    {
        return DB::transaction(function () use ($staff, $r) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if ($r->status !== 'booked') {
                throw new ApiException('This booking is already '.$r->status.'.', 'RESERVATION_LOCKED', 409);
            }
            $orders = app(OrderService::class);
            $ids = collect($r->table_ids ?? []);
            $order = $ids->isNotEmpty()
                ? $orders->openTable($staff, (int) $ids->first(), $r->guests, $ids->slice(1)->values()->all())
                : $orders->openNamed($staff, 'tab', mb_substr(($r->kind === 'banquet' ? 'Banquet ' : '').$r->customer_name, 0, 60), $r->phone, $r->guests);
            $r->update(['status' => 'seated', 'order_id' => $order->id]);
            $this->seatMenu($staff, $r, $order);
            AuditLogger::log(AuditEvents::RESERVATION_SEATED, $order->id, ['reservation_id' => $r->id], null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

            return $r;
        });
    }

    /** The banquet's agreed menu goes onto the new order as unsent lines (the kitchen gets them when the host sends the order). */
    private function seatMenu(Staff $staff, Reservation $r, Order $order): void
    {
        $orders = app(OrderService::class);
        $skipped = [];
        foreach (ReservationItem::where('reservation_id', $r->id)->orderBy('id')->get() as $l) {
            try {
                $orders->mutate($order->id, null, $staff, fn (Order $o) => $orders->addItem($o, $staff, ['item_id' => $l->item_id, 'qty' => $l->qty, 'client_key' => 'resv'.$r->id.'-'.$l->id]));
            } catch (ApiException $e) {
                $skipped[] = ['item_id' => $l->item_id, 'why' => $e->getMessage()];
            }
        }
        if ($skipped) {
            AuditLogger::log(AuditEvents::RESERVATION_CHANGED, $order->id, ['reservation_id' => $r->id, 'menu_lines_not_added' => $skipped], null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);
        }
    }

    /** @return array<string, mixed> */
    public function present(Reservation $r, ?CarbonInterface $now = null, bool $detail = false): array
    {
        $now ??= now();
        $tables = RestaurantTable::with('section:id,name')->whereIn('id', $r->table_ids ?? [])->get()->keyBy('id');
        $named = collect($r->table_ids ?? [])->map(fn ($id) => isset($tables[$id]) ? ($tables[$id]->section?->name ? $tables[$id]->section->name.' '.$tables[$id]->label : $tables[$id]->label) : (string) $id);
        [$status, $late] = $this->liveStatus($r, $now);
        $company = $r->company_id ? Company::find($r->company_id) : null;

        $out = [
            'id' => $r->id, 'kind' => $r->kind, 'type' => $r->kind === 'banquet' ? 'Banquet' : 'Reservation', 'stored_status' => $r->status,
            'status' => $status, 'late' => $late, 'starts_at' => $r->starts_at->toIso8601String(), 'duration_minutes' => (int) $r->duration_minutes,
            'table_ids' => $r->table_ids ?? [], 'rooms' => $named->implode(', '),
            'guests' => (int) $r->guests, 'customer' => $r->customer_name, 'phone' => $r->phone, 'comments' => $r->comments,
            'prepaid' => TotalsService::fmt(max(0, DepositService::balanceCents($r->id))), 'order_id' => $r->order_id,
            'company_id' => $r->company_id, 'company' => $company?->name,
            'menu_lines' => ReservationItem::where('reservation_id', $r->id)->count(),
            'started' => $r->started_at !== null, 'remind' => (bool) ($r->remind ?? true),
        ];
        if ($detail) {
            $out['deposit'] = DepositService::summary($r);
            $out['items'] = $this->items($r);
            $out['credit'] = $company ? ($acct = \App\Models\CreditAccount::where('company_id', $company->id)->first()) ? CreditService::present($acct) : null : null;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function items(Reservation $r): array
    {
        $rows = ReservationItem::where('reservation_id', $r->id)->orderBy('id')->get();
        $items = \App\Models\Catalog\Item::whereIn('id', $rows->pluck('item_id'))->get()->keyBy('id');
        $resolver = app(\App\Services\Catalog\PriceResolver::class);

        return $rows->map(fn ($l) => [
            'item_id' => $l->item_id, 'name' => $items[$l->item_id]->name ?? 'Item '.$l->item_id, 'qty' => (int) $l->qty, 'note' => $l->note,
            'price' => isset($items[$l->item_id]) && ($p = $resolver->resolve($items[$l->item_id])) ? number_format((float) $p['price'], 2, '.', '') : null,
        ])->values()->all();
    }

    /**
     * Replaces the banquet's menu: lines [{item_id, qty, note?}], optionally starting from a prepared special menu
     * (its lines are added, per-guest lines scaled to the party size).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function setItems(Staff $staff, Reservation $r, array $lines, ?int $menuId): void
    {
        if ($r->status !== 'booked') {
            throw new ApiException('The menu can only be changed before the party is seated.', 'RESERVATION_LOCKED', 409);
        }
        $merged = [];
        foreach ($lines as $l) {
            $id = (int) ($l['item_id'] ?? 0);
            $merged[$id] = ['qty' => ($merged[$id]['qty'] ?? 0) + max(1, min(5000, (int) ($l['qty'] ?? 1))), 'note' => isset($l['note']) ? mb_substr(trim((string) $l['note']), 0, 200) : ($merged[$id]['note'] ?? null)];
        }
        if ($menuId) {
            $menu = BanquetMenu::findOrFail($menuId);
            foreach (DB::table('banquet_menu_items')->where('menu_id', $menu->id)->get() as $m) {
                $q = max(1, min(5000, (int) $m->qty * ($m->per_guest ? (int) $r->guests : 1)));
                $merged[$m->item_id] = ['qty' => ($merged[$m->item_id]['qty'] ?? 0) + $q, 'note' => $merged[$m->item_id]['note'] ?? null];
            }
        }
        unset($merged[0]);
        $ids = array_keys($merged);
        if (\App\Models\Catalog\Item::whereIn('id', $ids)->where('is_active', true)->count() !== count($ids)) {
            throw new ApiException('One of the menu items does not exist or is switched off.', 'BAD_VALUE', 422);
        }
        DB::transaction(function () use ($r, $merged) {
            ReservationItem::where('reservation_id', $r->id)->delete();
            foreach ($merged as $id => $m) {
                ReservationItem::create(['reservation_id' => $r->id, 'item_id' => $id, 'qty' => $m['qty'], 'note' => $m['note']]);
            }
        });
        AuditLogger::log(AuditEvents::RESERVATION_CHANGED, null, ['reservation_id' => $r->id, 'menu_lines' => count($merged)], null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);
    }

    /** Tables (grouped by section, with position) and which of them are already booked in the window. @return array<string, mixed> */
    public function floor(string $startsAt, int $minutes, ?int $ignore): array
    {
        $start = \Illuminate\Support\Carbon::parse($startsAt);
        $end = $start->copy()->addMinutes($minutes);
        $booked = [];
        Reservation::whereIn('status', ['booked', 'seated'])->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))
            ->whereBetween('starts_at', [$start->copy()->subDay(), $end])->get()
            ->each(function (Reservation $o) use ($start, $end, &$booked) {
                if ($o->starts_at->lt($end) && $o->starts_at->copy()->addMinutes((int) $o->duration_minutes)->gt($start)) {
                    foreach ($o->table_ids ?? [] as $id) {
                        $booked[(int) $id] = $o->customer_name.' '.$o->starts_at->format('H:i');
                    }
                }
            });
        $busy = DB::table('order_tables')->whereNotNull('active_key')->pluck('table_id')->map(fn ($i) => (int) $i)->all();
        $byS = RestaurantTable::all()->groupBy('section_id');

        return ['sections' => \App\Models\Section::orderBy('sort_order')->get()->map(fn ($s) => [
            'id' => $s->id, 'name' => $s->name,
            'tables' => ($byS[$s->id] ?? collect())->map(fn ($t) => [
                'id' => $t->id, 'label' => $t->label, 'shape' => $t->shape, 'x' => (float) $t->pos_x, 'y' => (float) $t->pos_y, 'seats' => (int) $t->seats,
                'booked' => $booked[$t->id] ?? null, 'occupied' => $start->lte(now()->addMinutes(30)) && in_array($t->id, $busy, true),
            ])->values(),
        ])->values()];
    }

    /** The order the booking opened has been paid: the booking is done. */
    public function orderClosed(Order $order): void
    {
        Reservation::where('order_id', $order->id)->where('status', 'seated')->update(['status' => 'completed']);
    }

    /** @return array{0: string, 1: bool} */
    public function liveStatus(Reservation $r, CarbonInterface $now): array
    {
        if ($r->status === 'canceled') {
            return ['Canceled', false];
        }
        if ($r->status === 'no_show') {
            return ['No-show', false];
        }
        if ($r->status === 'requested') {
            return ['Awaiting confirmation', false];
        }
        if ($r->status === 'completed') {
            return ['Completed', false];
        }
        $end = $r->starts_at->copy()->addMinutes((int) $r->duration_minutes);
        if ($r->status === 'seated') {
            $left = (int) $now->diffInMinutes($end, false);

            return $left <= 0 ? ['Time is up.', false] : ($left <= (int) config('pos.reservations.running_out_minutes', 30) ? ['Time is running out.', false] : ['Seated', false]);
        }
        if ($now->gt($r->starts_at)) {
            $m = max(1, (int) $r->starts_at->diffInMinutes($now));

            return ["Late for $m min!", true];
        }
        $until = (int) $now->diffInMinutes($r->starts_at, false);

        return $until <= (int) config('pos.reservations.set_table_minutes', 90) ? ['Time to set the table!', false] : ['Active', false];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function clean(array $in): array
    {
        $kind = in_array($in['kind'] ?? 'reservation', ['reservation', 'banquet'], true) ? ($in['kind'] ?? 'reservation') : 'reservation';
        $name = trim((string) ($in['customer_name'] ?? ''));
        if ($name === '') {
            throw new ApiException('Customer name is required.', 'BAD_VALUE', 422);
        }
        $ids = collect($in['table_ids'] ?? [])->map(fn ($i) => (int) $i)->filter()->unique()->values();
        if ($ids->isNotEmpty() && RestaurantTable::whereIn('id', $ids)->count() !== $ids->count()) {
            throw new ApiException('One of the chosen tables does not exist.', 'BAD_VALUE', 422);
        }

        return [
            'kind' => $kind, 'starts_at' => $this->parseStart($in['starts_at'] ?? null),
            'duration_minutes' => max(15, min(1440, (int) ($in['duration_minutes'] ?? config("pos.reservations.default_minutes.$kind", 120)))),
            'table_ids' => $ids->all(), 'guests' => max(1, min(500, (int) ($in['guests'] ?? 2))), 'customer_name' => mb_substr($name, 0, 120),
            'phone' => isset($in['phone']) ? mb_substr(trim((string) $in['phone']), 0, 30) : null,
            'comments' => isset($in['comments']) ? mb_substr(trim((string) $in['comments']), 0, 500) : null,
            'company_id' => ! empty($in['company_id']) && Company::whereKey((int) $in['company_id'])->exists() ? (int) $in['company_id'] : null,
        ];
    }

    private function parseStart(mixed $v): \Illuminate\Support\Carbon
    {
        try {
            return \Illuminate\Support\Carbon::parse((string) $v);
        } catch (\Throwable) {
            throw new ApiException('Choose a valid date and time for the booking.', 'BAD_VALUE', 422);
        }
    }

    private function assertFree(Reservation $r, ?int $ignore): void
    {
        if (empty($r->table_ids)) {
            return;
        }
        $start = $r->starts_at;
        $end = $start->copy()->addMinutes((int) $r->duration_minutes);
        $clash = Reservation::whereIn('status', ['booked', 'seated'])->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))
            ->whereBetween('starts_at', [$start->copy()->subDay(), $end])->get()
            ->first(fn (Reservation $o) => $o->starts_at->lt($end) && $o->starts_at->copy()->addMinutes((int) $o->duration_minutes)->gt($start)
                && array_intersect($o->table_ids ?? [], $r->table_ids));
        if ($clash) {
            throw new ApiException("A table you chose is already booked then ({$clash->customer_name}, ".$clash->starts_at->format('H:i').').', 'TABLE_BOOKED', 409);
        }
    }
}
