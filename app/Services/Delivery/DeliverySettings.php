<?php

namespace App\Services\Delivery;

use App\Services\Sync\SyncConfig;

/** How delivery and pickup run at this outlet: the Back Office `delivery_setting` rule set (first active by code), else these defaults. */
final class DeliverySettings
{
    public const DEFAULTS = [
        'prep_mode' => 'manual', 'default_lead_minutes' => 30, 'default_promise_minutes' => 45, 'packing_enabled' => false, 'payment_policy' => 'on_return',
        'guest_policy' => 'pickup_only', 'out_of_area' => 'block', 'require_shift' => true, 'driver_max_open' => 0, 'return_minutes' => 45, 'require_proof' => false,
        'close_while_out' => false, 'fee_item_code' => '', 'workload_minutes' => 10, 'show_workload' => false, 'late_return_alert' => 0,
    ];

    /** @return array<string, mixed> */
    public static function get(): array
    {
        $rows = SyncConfig::active('delivery_setting');
        usort($rows, fn ($a, $b) => strcmp((string) ($a['code'] ?? ''), (string) ($b['code'] ?? '')));
        $d = $rows[0]['data'] ?? [];
        $out = self::DEFAULTS;
        foreach (self::DEFAULTS as $k => $default) {
            if (array_key_exists($k, $d) && $d[$k] !== null && $d[$k] !== '') {
                $out[$k] = is_bool($default) ? filter_var($d[$k], FILTER_VALIDATE_BOOLEAN) : (is_int($default) ? (int) $d[$k] : (string) $d[$k]);
            }
        }
        $out['default_promise_minutes'] = (int) ($d['default_promise_minutes'] ?? config('pos.delivery.promise_minutes', 45));
        $out['version'] = SyncConfig::version();

        return $out;
    }

    /** The delivery reasons set in the Back Office. @return list<array{code: string, name: string, requires_comment: bool}> */
    public static function reasons(string $kind): array
    {
        $out = [];
        foreach (SyncConfig::active('delivery_reason') as $r) {
            if (($r['data']['kind'] ?? '') === $kind) {
                $out[] = ['code' => (string) $r['code'], 'name' => (string) $r['name'], 'requires_comment' => (bool) ($r['data']['requires_comment'] ?? false)];
            }
        }
        if (! $out) {   // until the Back Office sends its own
            $out = $kind === 'cancel'
                ? [['code' => 'customer', 'name' => 'Customer cancelled', 'requires_comment' => false], ['code' => 'unreachable', 'name' => 'Customer unreachable', 'requires_comment' => false], ['code' => 'kitchen', 'name' => 'Kitchen could not make it', 'requires_comment' => true], ['code' => 'wrong_address', 'name' => 'Wrong or unserviceable address', 'requires_comment' => false], ['code' => 'other', 'name' => 'Other', 'requires_comment' => true]]
                : [['code' => 'none', 'name' => 'Nothing prepared yet', 'requires_comment' => false], ['code' => 'waste', 'name' => 'Waste', 'requires_comment' => true], ['code' => 'staff', 'name' => 'Eaten by staff', 'requires_comment' => false]];
        }

        return $out;
    }
}
