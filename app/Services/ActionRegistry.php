<?php

namespace App\Services;

use App\Models\Staff;

/**
 * What each dashboard button should look like for one employee. The browser
 * only renders this; it is never the thing that grants access.
 */
class ActionRegistry
{
    public const ENABLED = 'enabled';

    public const DISABLED = 'disabled';

    public const HIDDEN = 'hidden';

    /** @return array<string, array{label: string, state: string, href?: string, kind?: string, reason?: string}> */
    public static function forStaff(Staff $staff): array
    {
        $permissions = $staff->permissionCodes();
        $views = $staff->allowedViews();
        $out = [];
        $scope = is_array($staff->menu_scope) ? $staff->menu_scope : null;   // the Back Office limits this designation's advanced menu to these buttons

        foreach (config('pos.dashboard_actions') as $id => $def) {
            $entry = ['label' => $def['label'], 'state' => self::ENABLED];

            if (isset($def['href'])) {
                $entry['href'] = $def['href'];
            }
            if (isset($def['kind'])) {
                $entry['kind'] = $def['kind'];
            }

            $allowed = (! isset($def['permission']) || in_array($def['permission'], $permissions, true))
                && (! isset($def['view']) || in_array($def['view'], $views, true))
                && (! isset($def['roles']) || in_array($staff->role, $def['roles'], true));

            if ($scope !== null && ! in_array($id, $scope, true) && ! str_starts_with($id, 'session.') && $id !== 'nav.back') {
                $allowed = false;
            }

            if (! $allowed) {
                $entry['state'] = self::HIDDEN;
            } elseif (($def['status'] ?? 'available') === 'planned') {
                $entry['state'] = self::DISABLED;
                $entry['reason'] = 'Not available yet.';
            } elseif (($def['status'] ?? 'available') === 'disabled') {
                $entry['state'] = self::DISABLED;
                $entry['reason'] = $def['reason'] ?? 'Not available.';
            }

            if ($entry['state'] === self::ENABLED && in_array($id, ['nav.plugins', 'nav.tools'], true)) {
                $badge = self::badge($id);
                $badge && $entry['badge'] = $badge;
            }

            $out[$id] = $entry;
        }

        return $out;
    }

    /**
     * A small health badge for the Plugins and Tools buttons. Best effort: a badge problem never breaks the menu.
     *
     * @return array{state: string, text: string}|null
     */
    private static function badge(string $id): ?array
    {
        try {
            if ($id === 'nav.plugins') {
                $on = \App\Models\Plugin::where('enabled', true)->get(['health']);
                $bad = $on->whereIn('health', ['error', 'missing'])->count();

                return $bad ? ['state' => 'error', 'text' => $bad.' need attention'] : ($on->isNotEmpty() ? ['state' => 'ok', 'text' => $on->count().' on'] : null);
            }
            $devices = \App\Models\Device::where('enabled', true)->get(['status', 'host', 'last_seen_at']);
            $svc = app(\App\Services\Devices\DeviceService::class);
            $down = $devices->filter(fn ($d) => in_array($svc->effectiveStatus($d), ['offline', 'error'], true))->count();
            $stuck = \App\Models\PrintJob::whereIn('kind', array_keys(\App\Services\Devices\PrintService::ROLE_FOR_KIND))->whereIn('status', ['pending', 'failed'])
                ->where('created_at', '>=', now()->subDay())->count();
            $fiscal = \App\Models\FiscalReceipt::whereIn('status', ['failed', 'rejected'])->count();
            if ($down || $stuck || $fiscal) {
                return ['state' => $down ? 'error' : 'warn', 'text' => implode(', ', array_filter([$down ? $down.' offline' : null, $stuck ? $stuck.' unprinted' : null, $fiscal ? $fiscal.' unreported' : null]))];
            }

            return $devices->isNotEmpty() ? ['state' => 'ok', 'text' => $devices->count().' devices ok'] : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
