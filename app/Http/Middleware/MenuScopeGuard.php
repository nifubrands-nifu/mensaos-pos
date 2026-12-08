<?php

namespace App\Http\Middleware;

use App\Models\Staff;
use Closure;
use Illuminate\Http\Request;

/**
 * The advanced menu limit (set per designation in the Back Office) also holds when someone types the address or follows a link from another screen:
 * a person whose menu does not include a screen's button is sent back to the menu instead of seeing the screen. Work screens (orders, tabs, tills) are
 * never blocked here. The API keeps enforcing the till rights as before; this only closes the "I can still open it" gap.
 */
class MenuScopeGuard
{
    /** @var list<string> the management screens that have a button in the advanced menu */
    public const PAGES = ['banquets-reservations', 'host', 'credit-accounts', 'delco-orders', 'guests', 'event-tickets', 'table-assignments', 'floor-layout', 'reports', 'out-of-stock',
        'barcodes', 'notices', 'house-accounts', 'plugins', 'templates', 'tools'];

    public function handle(Request $request, Closure $next)
    {
        $staff = $request->user();
        if ($staff instanceof Staff && is_array($staff->menu_scope)) {
            $page = trim($request->path(), '/');
            $buttons = [];
            foreach ((array) config('pos.dashboard_actions') as $id => $def) {
                $href = (string) ($def['href'] ?? '');
                if ($href !== '' && $href[0] !== '/' && explode('?', $href)[0] === $page) {
                    $buttons[] = $id;
                }
            }
            if ($buttons && ! array_intersect($buttons, $staff->menu_scope)) {
                return redirect('/menu');
            }
        }

        return $next($request);
    }
}
