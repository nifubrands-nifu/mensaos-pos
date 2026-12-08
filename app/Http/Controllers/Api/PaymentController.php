<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Orders\OrderPresenter;
use App\Services\Payments\PaymentService;
use App\Services\Payments\PaymentSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Taking payments on an order (Phase 8). The money logic lives in PaymentService; plugins do the talking to providers. */
class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payments, private readonly OrderPresenter $presenter) {}

    /** Balance, what has been paid, and the payment methods that can be offered right now. */
    public function index(Request $request, Order $order): JsonResponse
    {
        $this->mayView($request, $order);

        return response()->json(['ok' => true, 'payment' => $this->payments->summary($order), 'tenders' => $this->payments->tenders(), 'order' => $this->presenter->present($order->refresh(), $request->user())]);
    }

    public function store(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'plugin_id' => ['required', 'string', 'max:60'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'fields' => ['nullable', 'array'],
            'revision' => ['nullable', 'integer', 'min:1'],
            'guest_bill_id' => ['nullable', 'integer'],
        ]);
        $bill = null;
        if (! empty($in['guest_bill_id'])) {
            // Paying one guest's share of a split table: the amount defaults to what that bill still owes and can never exceed it.
            $bill = \App\Models\GuestBill::where('order_id', $order->id)->where('status', 'active')->find($in['guest_bill_id'])
                ?? throw new ApiException('That bill is not active on this order.', 'BILL_NOT_FOUND', 404);
            $left = \App\Services\Orders\TotalsService::cents($bill->total) - \App\Services\Orders\GuestBillService::paidCents($bill);
            if ($left <= 0) {
                throw new ApiException('That bill is already paid.', 'BILL_ALREADY_PAID', 409);
            }
            if (isset($in['amount']) && \App\Services\Orders\TotalsService::cents((string) $in['amount']) > $left) {
                throw new ApiException('That is more than the '.\App\Services\Orders\TotalsService::fmt($left).' this bill still owes.', 'AMOUNT_EXCEEDS_BILL', 422);
            }
            $in['amount'] = $in['amount'] ?? \App\Services\Orders\TotalsService::fmt($left);
        }
        // The cashier saw a total on screen. If the order changed since, show the new one instead of charging a stale amount.
        if (isset($in['revision']) && (int) $in['revision'] !== (int) $order->revision) {
            throw new ApiException('This order changed on another device. It has been reloaded, so check the amount and try again.', 'REVISION_CONFLICT', 409,
                ['order' => $this->presenter->present($order, $request->user())]);
        }

        $r = $this->payments->start($order, $request->user(), $in['plugin_id'], isset($in['amount']) ? (string) $in['amount'] : null, $in['fields'] ?? [], $request->header('Idempotency-Key'));

        if ($bill && $r['created']) {
            \App\Models\Payment::whereKey($r['payment']->id)->update(['guest_bill_id' => $bill->id]);
            $r['payment']->refresh();
        }

        return $this->reply($request, $order, $r['payment'], $r['created'] ? 201 : 200);
    }

    /** The screen polls this while a mobile or card payment waits for the guest. */
    public function show(Request $request, Payment $payment): JsonResponse
    {
        $order = Order::findOrFail($payment->order_id);
        $this->mayView($request, $order);
        $payment = $this->payments->refresh($payment, $request->user());

        return $this->reply($request, $order, $payment);
    }

    /** The cashier types the M-Pesa code the guest shows. */
    public function code(Request $request, Payment $payment): JsonResponse
    {
        $in = $request->validate(['code' => ['required', 'string', 'max:40']]);
        $order = Order::findOrFail($payment->order_id);
        $this->mayView($request, $order);
        $payment = $this->payments->attachCode($payment, $in['code'], $request->user());

        return $this->reply($request, $order, $payment);
    }

    public function cancel(Request $request, Payment $payment): JsonResponse
    {
        $in = $request->validate(['authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $order = Order::findOrFail($payment->order_id);
        $this->mayView($request, $order);
        $payment = $this->payments->cancel($payment, $request->user(), $in['authorizer_pin'] ?? null);

        return $this->reply($request, $order, $payment);
    }

    private function reply(Request $request, Order $order, Payment $payment, int $status = 200): JsonResponse
    {
        $order->refresh();

        return response()->json([
            'ok' => true,
            'payment' => PaymentSummary::row($payment),
            'summary' => $this->payments->summary($order),
            'closed' => ! $order->isLive(),
            'order' => $this->presenter->present($order, $request->user()),
        ], $status);
    }

    private function mayView(Request $request, Order $order): void
    {
        $u = $request->user();
        if ((int) $order->waiter_id !== (int) $u->id && ! $u->hasPermission('F_AOT') && ! $u->isManager()) {
            throw new ApiException("That is another server's order.", 'FORBIDDEN', 403);
        }
    }

    /** What a voucher, coupon or points number is worth against this bill. Spends nothing. */
    public function redeemCheck(Request $r): JsonResponse
    {
        $in = $r->validate(['plugin_id' => ['required', 'string', 'max:80'], 'ref' => ['required', 'string', 'max:80'], 'balance' => ['required', 'numeric', 'min:0']]);
        $code = str_starts_with($in['plugin_id'], 'manual:') ? substr($in['plugin_id'], 7) : '';
        $t = collect(\App\Services\Sync\SyncConfig::manualTenders())->firstWhere('code', $code);
        if (! $t || empty($t['redeem'])) {
            return response()->json(['ok' => false, 'error' => 'That payment type has nothing to check.', 'code' => 'BAD_REQUEST'], 422);
        }
        $note = app(\App\Services\Payments\RedeemTenders::class)->check($t['redeem'], $in['ref'], \App\Services\Orders\TotalsService::cents($in['balance']));

        return response()->json(['ok' => true, 'note' => $note]);
    }
}
