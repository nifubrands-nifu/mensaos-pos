<?php

namespace App\Services\Kitchen;

use App\Services\Sync\SyncConfig;

/**
 * How this kitchen runs, from the Back Office `kitchen_setting` entity (one active row; the first by code wins), else the defaults:
 *
 *   serve_mode            dispatch  the kitchen bump makes a line READY; a dispatch screen (a second kitchen display) bumps it SERVED
 *                         auto      the kitchen bump makes it READY and it becomes SERVED by itself after auto_serve_seconds (0 = at once)
 *   require_chef          a line cannot start preparing or be bumped until a chef is on it
 *   display_hold_seconds  how long a finished collection/delivery order stays on the customer display
 *
 * The default (auto, 0 seconds, no chef needed) is the behaviour before these settings existed.
 */
final class KitchenSettings
{
    public const DEFAULTS = ['serve_mode' => 'auto', 'auto_serve_seconds' => 0, 'require_chef' => false, 'display_hold_seconds' => 60];

    /** @return array{serve_mode: string, auto_serve_seconds: int, require_chef: bool, display_hold_seconds: int} */
    public static function get(): array
    {
        $row = SyncConfig::active('kitchen_setting')[0]['data'] ?? [];
        $mode = in_array($row['serve_mode'] ?? '', ['dispatch', 'auto'], true) ? $row['serve_mode'] : self::DEFAULTS['serve_mode'];

        return ['serve_mode' => $mode, 'auto_serve_seconds' => max(0, min(3600, (int) ($row['auto_serve_seconds'] ?? self::DEFAULTS['auto_serve_seconds']))),
            'require_chef' => (bool) ($row['require_chef'] ?? self::DEFAULTS['require_chef']), 'display_hold_seconds' => max(0, min(3600, (int) ($row['display_hold_seconds'] ?? self::DEFAULTS['display_hold_seconds'])))];
    }
}
