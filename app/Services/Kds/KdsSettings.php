<?php

namespace App\Services\Kds;

use Illuminate\Support\Facades\DB;

/** The kitchen settings of the KDS guide (section 11), one JSON row in kds_settings, merged over the guide's defaults. */
final class KdsSettings
{
    public const DEFAULTS = [
        'skt_sec' => 1200, 'expo_buffer_sec' => 120, 'block_unstandardized' => false,
        'bands' => ['early' => 80, 'on_time' => 100, 'late' => 125, 'very_late' => 150],
        'reason_required_from' => 'late', 'wait_target_sec' => 120, 'accept_pin' => true,
        'reasons' => ['grill_overloaded' => 'Grill overloaded', 'missing_ingredient' => 'Missing ingredient', 'remake' => 'Remake', 'other' => 'Other'],
        'kli' => ['weights' => [0.30, 0.25, 0.25, 0.20], 'window_min' => 15, 'hold_min' => 10, 'levels' => [30, 60, 85], 'multipliers' => [1.0, 1.0, 1.15, 1.3],
            'max' => ['orders' => 12, 'occupancy' => 1, 'guests' => 60, 'open_items' => 30]],
        'expiring_pct' => 20, 'kitchen_departments' => ['Kitchen'],
        'voice' => ['volume' => 70, 'repeat_late_sec' => 120, 'quiet_in_low' => false],
    ];

    public static function get(): array
    {
        $row = DB::table('kds_settings')->where('key', 'kitchen')->value('value');

        return array_replace_recursive(self::DEFAULTS, $row ? (array) json_decode($row, true) : []);
    }

    /** @param array<string, mixed> $patch only known keys are kept */
    public static function put(array $patch): array
    {
        $cur = self::get();
        $clean = [];
        foreach (['skt_sec' => [60, 7200], 'expo_buffer_sec' => [0, 1800], 'wait_target_sec' => [30, 1800], 'expiring_pct' => [1, 90]] as $k => [$lo, $hi]) {
            isset($patch[$k]) && $clean[$k] = max($lo, min($hi, (int) $patch[$k]));
        }
        isset($patch['block_unstandardized']) && $clean['block_unstandardized'] = (bool) $patch['block_unstandardized'];
        if (isset($patch['kitchen_departments']) && is_array($patch['kitchen_departments'])) {
            $d = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 80), $patch['kitchen_departments']))));
            $d && $clean['kitchen_departments'] = $d;
        }
        isset($patch['accept_pin']) && $clean['accept_pin'] = (bool) $patch['accept_pin'];
        if (isset($patch['reason_required_from']) && in_array($patch['reason_required_from'], ['late', 'very_late', 'very_very_late', 'never'], true)) {
            $clean['reason_required_from'] = $patch['reason_required_from'];
        }
        if (isset($patch['bands']) && is_array($patch['bands'])) {
            $b = array_map('intval', array_replace($cur['bands'], array_intersect_key($patch['bands'], $cur['bands'])));
            if ($b['early'] < $b['on_time'] && $b['on_time'] <= $b['late'] && $b['late'] < $b['very_late']) {
                $clean['bands'] = $b;
            }
        }
        if (isset($patch['kli']['multipliers']) && count((array) $patch['kli']['multipliers']) === 4) {
            $clean['kli']['multipliers'] = array_map(fn ($m) => max(1.0, min(3.0, (float) $m)), array_values((array) $patch['kli']['multipliers']));
        }
        if (isset($patch['kli']['levels']) && count((array) $patch['kli']['levels']) === 3) {
            $l = array_map('intval', array_values((array) $patch['kli']['levels']));
            $l[0] < $l[1] && $l[1] < $l[2] && $clean['kli']['levels'] = $l;
        }
        if (isset($patch['kli']['max']) && is_array($patch['kli']['max'])) {
            foreach ($cur['kli']['max'] as $k => $v) {
                isset($patch['kli']['max'][$k]) && $clean['kli']['max'][$k] = max(1, (float) $patch['kli']['max'][$k]);
            }
        }
        if (isset($patch['voice']) && is_array($patch['voice'])) {
            isset($patch['voice']['volume']) && $clean['voice']['volume'] = max(0, min(100, (int) $patch['voice']['volume']));
            isset($patch['voice']['repeat_late_sec']) && $clean['voice']['repeat_late_sec'] = max(30, min(900, (int) $patch['voice']['repeat_late_sec']));
            isset($patch['voice']['quiet_in_low']) && $clean['voice']['quiet_in_low'] = (bool) $patch['voice']['quiet_in_low'];
        }
        $store = array_replace_recursive(self::get(), $clean);
        DB::table('kds_settings')->updateOrInsert(['key' => 'kitchen'], ['value' => json_encode($store), 'updated_at' => now()]);

        return $store;
    }

    /** early, on_time, late, very_late or very_very_late for a ratio of elapsed over standard (in percent). */
    public static function classify(float $pct, ?array $bands = null): string
    {
        $b = $bands ?? self::get()['bands'];

        return $pct < $b['early'] ? 'early' : ($pct <= $b['on_time'] ? 'on_time' : ($pct <= $b['late'] ? 'late' : ($pct <= $b['very_late'] ? 'very_late' : 'very_very_late')));
    }

    public const ORDER = ['early' => 0, 'on_time' => 1, 'late' => 2, 'very_late' => 3, 'very_very_late' => 4];
}
