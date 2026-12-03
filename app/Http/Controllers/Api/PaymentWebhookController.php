<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Where payment providers call back. No session: the secret in the URL authenticates the call. Always answers 200. */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentService $payments, string $plugin, string $token): JsonResponse
    {
        try {
            $understood = $payments->webhook($plugin, $token, $request);
        } catch (\Throwable $e) {
            report($e);
            $understood = false;
        }

        return response()->json(['ok' => true, 'received' => $understood]);
    }
}
