<?php

use App\Http\Middleware\ApiResponseShape;
use App\Http\Middleware\EnsureActiveAttendance;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureViewAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so even 404s for unknown /api paths get a request id and a code.
        $middleware->append(ApiResponseShape::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->append(\App\Http\Middleware\LanGuard::class);
        $middleware->append(\App\Http\Middleware\LicensedModule::class);        // other machines on the network must be paired

        // Payment providers call back without a browser session; each URL carries its own secret token.
        $middleware->validateCsrfTokens(except: ['api/webhooks/*', 'api/devices/heartbeat', 'iclock/*', 'api/sync/tick']);

        $middleware->api(prepend: [\App\Http\Middleware\TokenAuth::class]);   // bearer token -> the signed-in employee, before `auth` looks

        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');   // there is no named login route: the API answers 401 JSON, pages go to the start page

        $middleware->alias([
            'attendance.active' => EnsureActiveAttendance::class,
            'idempotent' => \App\Http\Middleware\Idempotent::class,
            'view.access' => EnsureViewAccess::class,
            'permission' => EnsurePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Everything under /api answers in JSON: { ok: false, error, code }.
        // A cashier never sees a PHP warning, a stack trace or an HTML error page.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null; // default rendering for non-API requests
            }

            if ($e instanceof \App\Exceptions\ApiException) {
                return response()->json($e->body(), $e->status);
            }
            if ($e instanceof AuthenticationException) {
                return response()->json(['ok' => false, 'code' => 'UNAUTHENTICATED', 'error' => 'Not authenticated.'], 401);
            }
            if ($e instanceof ValidationException) {
                return response()->json([
                    'ok' => false,
                    'code' => 'VALIDATION_FAILED',
                    'error' => collect($e->errors())->flatten()->first() ?? 'The request was not valid.',
                    'errors' => $e->errors(),
                ], 422);
            }

            $status = match (true) {
                $e instanceof TokenMismatchException => 419,
                $e instanceof ModelNotFoundException => 404,
                $e instanceof AuthorizationException => 403,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                default => 500,
            };

            $message = match (true) {
                $status === 404 => 'Not found.',
                $status === 403 => "You don't have permission to do that.",
                $status === 405 => 'Method not allowed.',
                $status === 419 => 'Your session expired. Reload the page and try again.',
                $status === 429 => 'Too many requests. Wait a moment and try again.',
                $status >= 500 => 'Something went wrong. The action may not have completed, so check before trying again.',
                default => 'The request could not be completed.',
            };

            $body = ['ok' => false, 'code' => ApiResponseShape::codeFor($status), 'error' => $message];
            if ($status >= 500 && config('app.debug')) {
                $body['detail'] = $e->getMessage(); // message only, never a trace
            }

            return response()->json($body, $status);
        });
    })->create();
