<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Guards a route behind an Appendix A permission code: `permission:F_CHO`. */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $code): Response
    {
        if (! $request->user()->hasPermission($code)) {
            AuditLogger::log(AuditEvents::PERMISSION_DENIED, null, [
                'permission' => $code, 'path' => $request->path(), 'method' => $request->method(),
            ]);

            return response()->json(['ok' => false, 'error' => "You don't have permission to do that ({$code})."], 403);
        }

        return $next($request);
    }
}
