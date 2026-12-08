<?php

namespace App\Services\Orders;

use App\Services\Sync\SyncConfig;

/**
 * How tables are served at this site, from the Back Office `service_setting` entity (one active row; the first by code wins).
 *
 *   use_courses   OFF by default. When on, dine-in items belong to a course and wait until the course is fired.
 *                 When off, Send simply sends everything new, whatever the item's default course is.
 *   ask_guests    ON by default. Picking a free table first asks how many guests are sitting down.
 *   assign_tables OFF by default. When on, a waiter sees and opens only the tables or sections a manager gave them.
 *
 * `config('pos.courses.enabled')` (true/false) overrides the Back Office, for tests and for a till run on its own.
 */
final class ServiceRules
{
    public const DEFAULTS = ['use_courses' => false, 'ask_guests' => true, 'assign_tables' => false];

    /** @return array{use_courses: bool, ask_guests: bool, assign_tables: bool} */
    public static function get(): array
    {
        $row = SyncConfig::active('service_setting')[0]['data'] ?? [];
        $courses = config('pos.courses.enabled');

        return [
            'use_courses' => $courses !== null ? (bool) $courses : (bool) ($row['use_courses'] ?? self::DEFAULTS['use_courses']),
            'ask_guests' => (bool) ($row['ask_guests'] ?? self::DEFAULTS['ask_guests']),
            'assign_tables' => (bool) ($row['assign_tables'] ?? self::DEFAULTS['assign_tables']),
        ];
    }

    public static function coursesOn(): bool
    {
        return self::get()['use_courses'];
    }
}
