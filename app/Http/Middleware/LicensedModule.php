<?php

namespace App\Http\Middleware;

use App\Services\Sync\LicensedModules;
use Closure;
use Illuminate\Http\Request;

/** Keeps the screens and calls of a module this installation is not licensed for closed. Selling is never affected. */
class LicensedModule
{
    public function handle(Request $request, Closure $next)
    {
        $module = LicensedModules::ofPath(ltrim($request->path(), '/'));
        if ($module && ! LicensedModules::has($module)) {
            $msg = 'This is not part of your MensaOS licence. Ask your administrator to add it in the Back Office.';
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['ok' => false, 'code' => 'NOT_LICENSED', 'error' => $msg, 'message' => $msg], 403);
            }

            return response($msg, 403);
        }

        return $next($request);
    }
}
