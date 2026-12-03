<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Tip;
use App\Services\Payments\TipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TipController extends Controller
{
    public function __construct(private readonly TipService $tips) {}

    private function mayTouch(Request $r, Order $o): void
    {
        $me = $r->user();
        abort_unless($me->isManager() || $me->hasPermission('REPORTS_VIEW') || (int) $o->waiter_id === (int) $me->id || (int) $o->closed_by_staff_id === (int) $me->id, 403, 'That order belongs to another employee.');
    }

    public function index(Request $r, Order $order): JsonResponse
    {
        $this->mayTouch($r, $order);

        return response()->json(['ok' => true, 'enabled' => TipService::enabled(), 'kinds' => Tip::KINDS, 'tips' => $this->tips->forOrder($order)]);
    }

    public function store(Request $r, Order $order): JsonResponse
    {
        $this->mayTouch($r, $order);
        $in = $r->validate(['payment_id' => ['required', 'integer'], 'kind' => ['required', 'string', 'max:10'], 'amount' => ['required', 'string', 'max:12']]);
        $this->tips->record($r->user(), $order, (int) $in['payment_id'], $in['kind'], $in['amount'], $r->header('Idempotency-Key'));

        return response()->json(['ok' => true, 'tips' => $this->tips->forOrder($order)], 201);
    }

    public function cancel(Request $r, Order $order, Tip $tip): JsonResponse
    {
        $this->mayTouch($r, $order);
        abort_unless((int) $tip->order_id === (int) $order->id, 404);
        $in = $r->validate(['reason' => ['required', 'string', 'max:200']]);
        $this->tips->cancel($r->user(), $tip, $in['reason']);

        return response()->json(['ok' => true, 'tips' => $this->tips->forOrder($order)]);
    }
}
