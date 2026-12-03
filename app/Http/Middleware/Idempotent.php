<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a retried write safe. A client sends `Idempotency-Key: <uuid>` on a
 * command that creates something (a line, an order, a print job). The first
 * successful response is stored and replayed for any retry with the same key,
 * so a dropped connection can never create a duplicate. Reusing a key for a
 * different request is refused; a retry while the first is still running gets 409.
 * Failures are not stored, so a corrected retry runs normally.
 */
class Idempotent
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        if (! $request->user() || ! is_string($key) || $key === '') {
            return $next($request);
        }
        if (! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $key)) {
            return $this->error('Idempotency-Key must be 1 to 64 letters, digits or - _ . :', 'BAD_IDEMPOTENCY_KEY', 400);
        }

        $staffId = $request->user()->id;
        $fingerprint = hash('sha256', $request->method().' '.$request->path().' '.$request->getContent());

        try {
            $record = IdempotencyKey::create(['staff_id' => $staffId, 'key' => $key, 'fingerprint' => $fingerprint]);
        } catch (QueryException $e) {
            $existing = IdempotencyKey::where('staff_id', $staffId)->where('key', $key)->first();
            if (! $existing) {
                throw $e;
            }
            if ($existing->fingerprint !== $fingerprint) {
                return $this->error('This Idempotency-Key was already used for a different request.', 'IDEMPOTENCY_KEY_REUSED', 422);
            }
            if ($existing->status_code === null && $existing->created_at?->lt(now()->subMinutes(2))) {
                // The first attempt died without finishing (e.g. the process was killed): free the key.
                $existing->delete();

                return $this->handle($request, $next);
            }
            if ($existing->status_code === null) {
                return $this->error('The first attempt of this request is still being processed.', 'REQUEST_IN_PROGRESS', 409);
            }

            return response()->json(json_decode($existing->response, true), $existing->status_code)
                ->header('Idempotent-Replay', 'true');
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $record->delete();
            throw $e;
        }

        if ($response instanceof JsonResponse && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $record->update(['status_code' => $response->getStatusCode(), 'response' => $response->getContent()]);
        } else {
            $record->delete(); // not a success: let a corrected retry run
        }

        return $response;
    }

    private function error(string $message, string $code, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $message, 'code' => $code], $status);
    }
}
