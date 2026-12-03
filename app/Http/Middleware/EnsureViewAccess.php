<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Guards a route behind an Orders-section view mode: `view.access:tabs`. */
class EnsureViewAccess
{
    public function handle(Request $request, Closure $next, string $view): Response
    {
        if (! in_array($view, $request->user()->allowedViews(), true)) {
            AuditLogger::log(AuditEvents::PERMISSION_DENIED, null, [
                'view' => $view, 'path' => $request->path(), 'method' => $request->method(),
            ]);

            return response()->json(['ok' => false, 'error' => "Your role doesn't have access to this view."], 403);
        }

        return $next($request);
    }
}
