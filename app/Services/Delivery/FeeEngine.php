<?php

namespace App\Services\Delivery;

use App\Services\Sync\SyncConfig;
use Illuminate\Support\Carbon;

/** Delivery fee from the Back Office zones: a flat zone fee, free above a basket value, a peak-hour surcharge. Nothing here is hard-coded tariff. */
final class FeeEngine
{
    /** @return list<array<string, mixed>> */
    public static function zones(): array
    {
        return SyncConfig::active('delivery_zone');
    }

    public static function configured(): bool
    {
        return self::zones() !== [];
    }

    /** The zone whose area list contains this district (case-insensitive), or null. @return array<string, mixed>|null */
    public static function resolve(?string $district): ?array
    {
        $d = mb_strtolower(trim((string) $district));
        if ($d === '') {
            return null;
        }
        foreach (self::zones() as $z) {
            foreach (explode(',', (string) ($z['data']['areas'] ?? '')) as $area) {
                if (mb_strtolower(trim($area)) === $d) {
                    return $z;
                }
            }
        }

        return null;
    }

    public static function zone(?string $code): ?array
    {
        foreach (self::zones() as $z) {
            if ((string) $z['code'] === (string) $code) {
                return $z;
            }
        }

        return null;
    }

    private static function cents(mixed $v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /**
     * @return array{zone: ?string, zone_name: ?string, fee_cents: int, base_cents: int, surcharge_cents: int, free: bool, peak: bool, min_order_cents: int, below_minimum: bool, lead_minutes: int, rule_version: ?int, subtotal_cents: int}
     */
    public static function quote(?string $zoneCode, int $subtotalCents, ?Carbon $at = null): array
    {
        $at ??= now();
        $z = self::zone($zoneCode);
        $cfg = DeliverySettings::get();
        $out = ['zone' => null, 'zone_name' => null, 'fee_cents' => 0, 'base_cents' => 0, 'surcharge_cents' => 0, 'free' => false, 'peak' => false, 'min_order_cents' => 0, 'below_minimum' => false,
            'lead_minutes' => (int) $cfg['default_lead_minutes'], 'rule_version' => SyncConfig::version(), 'subtotal_cents' => $subtotalCents];
        if (! $z) {
            return $out;
        }
        $d = $z['data'];
        $base = self::cents($d['fee'] ?? 0);
        $freeOver = ($d['free_over'] ?? '') !== '' && $d['free_over'] !== null ? self::cents($d['free_over']) : null;
        $free = $freeOver !== null && $subtotalCents >= $freeOver;
        $peak = false;
        $extra = 0;
        $from = (string) ($d['peak_from'] ?? '');
        $to = (string) ($d['peak_to'] ?? '');
        if (preg_match('/^\d{1,2}:\d{2}$/', $from) && preg_match('/^\d{1,2}:\d{2}$/', $to) && self::cents($d['peak_extra'] ?? 0) > 0) {
            $t = $at->format('H:i');
            $f = str_pad($from, 5, '0', STR_PAD_LEFT);
            $e = str_pad($to, 5, '0', STR_PAD_LEFT);
            $peak = $f <= $e ? ($t >= $f && $t <= $e) : ($t >= $f || $t <= $e);
            $extra = $peak ? self::cents($d['peak_extra']) : 0;
        }
        $min = ($d['min_order'] ?? '') !== '' && $d['min_order'] !== null ? self::cents($d['min_order']) : 0;

        return ['zone' => (string) $z['code'], 'zone_name' => (string) $z['name'], 'base_cents' => $base, 'surcharge_cents' => $free ? 0 : $extra, 'fee_cents' => $free ? 0 : $base + $extra, 'free' => $free, 'peak' => $peak,
            'min_order_cents' => $min, 'below_minimum' => $min > 0 && $subtotalCents < $min, 'lead_minutes' => (int) ($d['lead_minutes'] ?? $cfg['default_lead_minutes']), 'rule_version' => SyncConfig::version(), 'subtotal_cents' => $subtotalCents] + $out;
    }
}
