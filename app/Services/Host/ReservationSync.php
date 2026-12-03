<?php

namespace App\Services\Host;

use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\RestaurantTable;
use App\Services\Service\DepositService;
use App\Services\Sync\Journal;
use Illuminate\Support\Carbon;

/**
 * Keeps reservations the same here and in the Back Office (online bookings, staff bookings, host-stand bookings).
 *
 *   Back Office -> till   GET bookings (every sync). Bookings are matched on the Back Office number; a till booking the Back Office has
 *                         since numbered is matched on its P-<id> reference. The Back Office is the master for a booking it holds: its time,
 *                         party and cancellation win, but a till never lets a seated or finished booking slip backwards.
 *   till -> Back Office   journal event `reservation.synced` whenever a reservation is created or its status, arrival or table changes.
 *                         The event id includes the state, so a repeat is a no-op there, and the Back Office never moves a booking backwards.
 */
final class ReservationSync
{
    private const RANK = ['requested' => 0, 'booked' => 1, 'seated' => 2, 'completed' => 3, 'canceled' => 3, 'no_show' => 3];

    private const FROM_BO = ['requested' => 'requested', 'confirmed' => 'booked', 'seated' => 'seated', 'completed' => 'completed', 'cancelled' => 'canceled', 'no_show' => 'no_show'];

    public static function register(): void
    {
        Reservation::saved(function (Reservation $r) {
            if (Reservation::$applyingRemote || $r->kind !== 'reservation') {
                return;
            }
            try {
                self::record($r);
            } catch (\Throwable $e) {
                report($e);                                  // the till must never fail because the journal could not be written
            }
        });
    }

    public static function ref(Reservation $r): string
    {
        return $r->external_number ?: 'P-'.$r->id;
    }

    public static function record(Reservation $r): void
    {
        $labels = RestaurantTable::whereIn('id', $r->table_ids ?? [])->orderBy('label')->pluck('label')->all();
        $state = implode(':', [$r->id, $r->status, $r->arrived_at ? 1 : 0, md5(json_encode($r->table_ids ?? [])), md5($r->starts_at->toIso8601String().$r->guests.$r->customer_name)]);
        Journal::record('reservation.synced', 'reservation:'.$state, now(), [
            'ref' => self::ref($r), 'status' => $r->status, 'guest' => $r->customer_name, 'phone' => $r->phone, 'party_size' => (int) $r->guests,
            'starts_at' => $r->starts_at->copy()->utc()->toIso8601String(), 'duration_min' => (int) $r->duration_minutes, 'table' => $labels[0] ?? null,
            'notes' => $r->comments, 'arrived_at' => $r->arrived_at?->copy()->utc()->toIso8601String(), 'seated_at' => $r->status === 'seated' ? now()->utc()->toIso8601String() : null,
            'cancel_reason' => $r->cancel_reason,
        ]);
    }

    /** Copies the Back Office's deposit entries into the till ledger once each (key bo:<number>:<id>). @return int entries added */
    private function deposits(?Reservation $r, array $entries, string $number): int
    {
        if (! $r) {
            return 0;
        }
        $n = 0;
        $map = ['received' => 'deposit', 'refund' => 'refund', 'forfeit' => 'forfeit'];
        foreach ($entries as $e) {
            $type = $map[$e['type'] ?? ''] ?? null;
            $cents = (int) ($e['amount_cents'] ?? 0);
            $id = (int) ($e['id'] ?? 0);
            if (! $type || $cents <= 0 || $id <= 0) {
                continue;
            }
            $key = mb_substr('bo:'.$number.':'.$id, 0, 64);
            if (ReservationPayment::where('idempotency_key', $key)->exists()) {
                continue;
            }
            ReservationPayment::create(['reservation_id' => $r->id, 'type' => $type, 'amount' => $cents / 100, 'method' => isset($e['method']) ? mb_substr((string) $e['method'], 0, 20) : null,
                'reference' => 'Back Office', 'reason' => $type === 'forfeit' ? 'Kept by the house' : null, 'staff_id' => null, 'idempotency_key' => $key]);
            $n++;
        }
        if ($n) {
            $r->forceFill(['prepaid' => max(0, DepositService::balanceCents($r->id)) / 100])->save();
        }

        return $n;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the `reservations` of the bookings feed
     * @return array{created: int, updated: int}
     */
    public function apply(array $rows): array
    {
        $out = ['created' => 0, 'updated' => 0];
        Reservation::$applyingRemote = true;
        try {
            foreach ($rows as $b) {
                $number = (string) ($b['number'] ?? '');
                $to = self::FROM_BO[$b['status'] ?? ''] ?? null;
                if ($number === '' || ! $to || empty($b['starts_at'])) {
                    continue;
                }
                $local = Reservation::where('external_number', $number)->first();
                if (! $local && ! empty($b['pos_ref']) && preg_match('/^P-(\d+)$/', (string) $b['pos_ref'], $m)) {
                    $local = Reservation::where('id', (int) $m[1])->whereNull('external_number')->first();
                    $local?->forceFill(['external_number' => $number])->save();
                }
                $tableIds = RestaurantTable::whereRaw('lower(label) = ?', [mb_strtolower((string) ($b['table'] ?? ''))])->pluck('id')->map(fn ($i) => (int) $i)->all();
                $fields = ['customer_name' => mb_substr((string) ($b['guest'] ?? 'Guest'), 0, 120), 'phone' => isset($b['phone']) ? mb_substr((string) $b['phone'], 0, 30) : null, 'guests' => max(1, (int) ($b['party_size'] ?? 1)),
                    'starts_at' => Carbon::parse($b['starts_at']), 'duration_minutes' => max(15, (int) ($b['duration_min'] ?? 90)), 'comments' => isset($b['notes']) ? mb_substr((string) $b['notes'], 0, 500) : null];
                $dep = ['deposit_status' => isset($b['deposit_status']) && $b['deposit_status'] !== 'none' ? mb_substr((string) $b['deposit_status'], 0, 12) : null,
                    'deposit_asked' => ! empty($b['deposit_cents']) ? (int) $b['deposit_cents'] / 100 : null, 'deposit_due_at' => ! empty($b['deposit_due_at']) ? Carbon::parse($b['deposit_due_at']) : null];
                if (! $local) {
                    if (in_array($to, ['canceled', 'no_show', 'completed'], true)) {
                        continue;                                                       // never seen it and it is over: nothing to show
                    }
                    Reservation::create($fields + ['kind' => 'reservation', 'status' => $to, 'external_number' => $number, 'source' => (string) ($b['source'] ?? 'staff'), 'table_ids' => $tableIds,
                        'arrived_at' => ! empty($b['arrived_at']) ? Carbon::parse($b['arrived_at']) : null, 'created_by_staff_id' => null] + $dep);
                    $this->deposits($local = Reservation::where('external_number', $number)->first(), (array) ($b['deposit_entries'] ?? []), $number);
                    $out['created']++;
                    continue;
                }
                $patch = [];
                $final = in_array($local->status, ['seated', 'completed', 'canceled', 'no_show'], true);
                if (! $final) {
                    $patch = $fields + ($tableIds && empty($local->table_ids) ? ['table_ids' => $tableIds] : []);
                }
                if ($local->status !== $to && (self::RANK[$to] ?? 0) > (self::RANK[$local->status] ?? 0) && in_array($to, ['canceled', 'no_show'], true) && ! $final) {
                    $patch['status'] = $to;                                              // cancelled or marked no-show in the Back Office
                    $patch['cancel_reason'] = $to === 'canceled' ? 'Cancelled in the Back Office' : 'No-show';
                } elseif ($local->status === 'requested' && $to === 'booked') {
                    $patch['status'] = 'booked';                                         // staff confirmed an online request
                }
                if (! $local->arrived_at && ! empty($b['arrived_at'])) {
                    $patch['arrived_at'] = Carbon::parse($b['arrived_at']);
                }
                $local->fill($patch + $dep);                                             // money is the Back Office's even when the guest is already seated here
                $mirrored = $this->deposits($local, (array) ($b['deposit_entries'] ?? []), $number);
                if ($local->isDirty() || $mirrored) {
                    $local->save();
                    $out['updated']++;
                }
            }
        } finally {
            Reservation::$applyingRemote = false;
        }

        return $out;
    }
}
