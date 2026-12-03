<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Services\Sync\SyncState;

/**
 * "Is this till ready to trade?" for the hardware: one line per role, from what the devices last proved.
 *   ok          proven recently (printer reached, drawer told to open, scan or display feed seen)
 *   unverified  assigned, but nothing has proved it works yet (press Check, or scan something)
 *   fail        assigned and not answering
 *   missing     nothing assigned (required roles only count against readiness)
 */
final class Hardware
{
    /** Roles that stop a till being "ready" when missing or failing. */
    public const REQUIRED = ['receipt_printer'];

    public function __construct(private readonly DeviceService $devices) {}

    /** Remembers that a scanner or customer display was seen working (at most once a minute). */
    public static function noteSeen(string $what): void
    {
        $key = 'hw_seen_'.$what;
        $last = SyncState::get($key);
        if (! $last || strtotime((string) $last) < time() - 60) {
            SyncState::put($key, now()->toIso8601String());
        }
    }

    /** @return array{ready: bool, items: list<array<string, mixed>>} */
    public function report(bool $probe = false, bool $slips = false, ?int $actor = null): array
    {
        $items = [];
        foreach ((array) config('pos.devices.roles', []) as $role => $meta) {
            $d = $this->devices->forRole($role);
            $required = in_array($role, self::REQUIRED, true);
            $row = ['role' => $role, 'label' => $meta['label'], 'required' => $required, 'device' => $d?->name, 'device_id' => $d?->id];
            if (! $d) {
                $items[] = $row + ['state' => 'missing', 'message' => 'Nothing assigned.'];

                continue;
            }
            if ($probe && in_array($d->driver, ['escpos-network', 'tcp', 'cups', 'file'], true)) {
                $r = $this->devices->test($d);
                $d->refresh();
                if ($r['ok'] && $slips && $d->type === 'printer') {
                    $r = $this->devices->identify($d, $actor);
                }
                $items[] = $row + ['state' => $r['ok'] ? 'ok' : 'fail', 'message' => $r['message']];

                continue;
            }
            $items[] = $row + $this->fromMemory($role, $d);
        }
        $ready = collect($items)->where('required', true)->every(fn ($i) => $i['state'] !== 'missing' && $i['state'] !== 'fail');

        return ['ready' => $ready, 'items' => $items];
    }

    /** @return array{state: string, message: string} */
    private function fromMemory(string $role, Device $d): array
    {
        $seenKey = ['scanner' => 'hw_seen_scanner', 'customer_display' => 'hw_seen_display'][$role] ?? null;
        if ($seenKey) {
            $at = SyncState::get($seenKey);

            return $at ? ['state' => 'ok', 'message' => 'Last seen working '.\Illuminate\Support\Carbon::parse($at)->diffForHumans().'.'] : ['state' => 'unverified', 'message' => $role === 'scanner' ? 'Scan any item barcode at the order screen to prove it.' : 'Open the customer display screen to prove it.'];
        }
        if ($d->status === 'offline' || $d->status === 'error') {
            return ['state' => 'fail', 'message' => (string) ($d->status_message ?: 'Not answering.')];
        }
        if ($d->status === 'online' && $d->last_seen_at && $d->last_seen_at->gt(now()->subDay())) {
            return ['state' => 'ok', 'message' => 'Answered '.$d->last_seen_at->diffForHumans().'.'];
        }

        return ['state' => 'unverified', 'message' => 'Press Check to test it.'];
    }
}
