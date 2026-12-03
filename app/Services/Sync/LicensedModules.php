<?php

namespace App\Services\Sync;

use Illuminate\Support\Str;

/**
 * What the Back Office's licence says this installation may use. It arrives with the heartbeat and is kept, so a till that is offline keeps the
 * last answer. Until a till has heard from a licence that lists modules (an older server, or not linked yet) nothing is taken away, and the
 * selling screens (order, payment, till, tabs, floor) are never gated at all.
 */
class LicensedModules
{
    /** Web or API path pattern => the module that owns it. */
    public const PATHS = [
        'kds' => ['kitchen-display', 'kitchen-display/*', 'api/station/*', 'station/*', 'api/kds/*', 'kds/*'],
        'attendance' => ['attendance', 'attendance/*', 'api/attendance/*', 'iclock/*', 'api/devices/*'],
        'reservations' => ['banquets-reservations', 'api/reservations*', 'api/banquet-menus*', 'reservations*', 'banquet-menus*'],
        'delivery' => ['delco-orders', 'api/delivery*', 'delivery*'],
        'loyalty' => ['api/orders/*/loyalty*', 'orders/*/loyalty*'],
    ];

    /** @return list<string>|null null = everything allowed */
    public static function modules(): ?array
    {
        $st = SyncState::get('license');
        $st = is_array($st) ? $st : [];

        return isset($st['modules']) && is_array($st['modules']) ? array_values(array_map('strval', $st['modules'])) : null;
    }

    public static function has(string $module): bool
    {
        $m = self::modules();

        return $m === null || $module === 'core' || in_array($module, $m, true);
    }

    public static function ofPath(string $path): ?string
    {
        foreach (self::PATHS as $module => $patterns) {
            foreach ($patterns as $p) {
                if (Str::is($p, $path)) {
                    return $module;
                }
            }
        }

        return null;
    }

    /** Which module a plugin needs. */
    public static function ofPlugin(string $id, string $type): ?string
    {
        return match (true) {
            $type === 'loyalty', $id === 'mensaos-wallet' => 'loyalty',
            $type === 'fiscal' => 'fiscal',
            $type === 'attendance' => 'attendance',
            default => null,
        };
    }
}
