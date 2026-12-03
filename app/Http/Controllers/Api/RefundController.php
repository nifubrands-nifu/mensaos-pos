<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\PaymentSummary;
use App\Services\Payments\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    public function __construct(private readonly RefundService $refunds) {}

    /** Closed sale lookup for the refund screen: its payments with what is still refundable. */
    public function lookup(Request $request, Order $order): JsonResponse
    {
        $u = $request->user();
        if (! $u->hasPermission('REFUND') && ! $u->isManager() && (int) $order->waiter_id !== (int) $u->id) {
            return response()->json(['ok' => false, 'error' => "That is another server's order.", 'code' => 'FORBIDDEN'], 403);
        }
        $payments = Payment::where('order_id', $order->id)->where('status', Payment::SUCCEEDED)->orderBy('id')->get()->map(fn ($p) => PaymentSummary::row($p))->all();

        return response()->json(['ok' => true, 'order' => ['id' => $order->id, 'status' => $order->status, 'closed_at' => $order->closed_at?->toIso8601String(), 'tab_name' => $order->tab_name], 'payments' => $payments]);
    }

    public function store(Request $request): JsonResponse
    {
        $in = $request->validate([
            'payment_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'min:0.01'], 'reason' => ['required', 'string', 'min:3', 'max:250'],
            'manual' => ['nullable', 'boolean'], 'authorizer_pin' => ['nullable', 'string', 'max:12'],
        ]);
        $payment = Payment::findOrFail($in['payment_id']);
        $r = $this->refunds->refund($request->user(), $payment, (string) $in['amount'], $in['reason'], (bool) ($in['manual'] ?? false), $in['authorizer_pin'] ?? null, $request->header('Idempotency-Key'));
        $ok = $r['refund']->status === 'succeeded';

        return response()->json(['ok' => $ok, 'error' => $ok ? null : $r['refund']->message, 'refund' => RefundService::row($r['refund']),
            'payment' => PaymentSummary::row($payment->refresh())], $ok ? ($r['created'] ? 201 : 200) : 502);
    }
}
