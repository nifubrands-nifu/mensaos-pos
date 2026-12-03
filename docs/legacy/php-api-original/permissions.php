<?php
declare(strict_types=1);

/**
 * Which "Orders" section view modes each role is allowed to switch to.
 * Keys must match the `view` values the frontend/API use elsewhere:
 * 'tabs' | 'floor_plan' | 'all_tables' | 'by_waiter'.
 *
 * Assumption (not specified in the brief): servers can work Tabs,
 * the Floor Plan, and All Tables, but By Waiter — which surfaces every
 * other server's order detail — is manager-only oversight. Adjust
 * this map if that's not the intended split.
 */
return [
    'manager' => ['tabs', 'floor_plan', 'all_tables', 'by_waiter'],
    'server'  => ['tabs', 'floor_plan', 'all_tables'],
];
