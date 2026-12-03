<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request an id (echoed in the X-Request-Id header, the audit log
 * and the JSON body) and makes sure each JSON error under /api carries a
 * machine-readable `code`. `ok` and `error` are untouched, so existing screens
 * keep working.
 */
class ApiResponseShape
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->header('X-Request-Id');
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9-]{8,64}$/', $id)) {
            $id = (string) Str::uuid();
        }
        $request->attributes->set('request_id', $id);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        if ($request->is('api/*') && $response instanceof JsonResponse) {
            // Money and weights stay numbers with a decimal point (18.0, not 18) so every client reads them the same way.
            $orig = $response->getOriginalContent();
            if (is_array($orig) || is_object($orig)) {
                $response->setEncodingOptions($response->getEncodingOptions() | JSON_PRESERVE_ZERO_FRACTION);
                $response->setData($orig);
            }
            $data = $response->getData(true);
            if (is_array($data)) {
                if (($data['ok'] ?? null) === false && ! isset($data['code'])) {
                    $data['code'] = self::codeFor($response->getStatusCode());
                }
                $data['request_id'] = $id;
                $response->setData($data);
            }
        }

        return $response;
    }

    public static function codeFor(int $status): string
    {
        return match (true) {
            $status === 400 => 'BAD_REQUEST',
            $status === 401 => 'UNAUTHENTICATED',
            $status === 403 => 'FORBIDDEN',
            $status === 404 => 'NOT_FOUND',
            $status === 405 => 'METHOD_NOT_ALLOWED',
            $status === 409 => 'CONFLICT',
            $status === 419 => 'CSRF_MISMATCH',
            $status === 422 => 'VALIDATION_FAILED',
            $status === 429 => 'TOO_MANY_ATTEMPTS',
            default => $status >= 500 ? 'SERVER_ERROR' : 'ERROR',
        };
    }
}
