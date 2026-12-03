<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OpenOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TakeoutController extends Controller
{
    public function index(): JsonResponse
    {
        $all = OpenOrders::fetch(['order_type' => 'take_out', 'include_held' => true]);
        $tones = \App\Services\OrderTones::for($all->pluck('id')->all());
        $byWaiter = $all->groupBy('waiter_id');

        $waiters = OpenOrders::waitersFor('take_out')->map(fn ($w) => [
            'id' => $w->id,
            'name' => $w->name,
            'orders' => ($byWaiter[$w->id] ?? collect())->map(fn ($o) => ['customer_name' => $o['tab_name'], 'customer_phone' => $o['customer_phone'] ?? null] + OpenOrders::card($o, $tones))->values(),
        ])->values();

        return response()->json(['ok' => true, 'waiters' => $waiters]);
    }

    public function store(Request $request): JsonResponse
    {
        $name = trim((string) $request->input('customer_name', ''));
        $phone = trim((string) $request->input('customer_phone', ''));
        $guestCount = max(1, (int) $request->input('guest_count', 1));

        if ($name === '') {
            return response()->json(['ok' => false, 'error' => 'Customer name is required.'], 400);
        }
        if (mb_strlen($name) > 60) {
            return response()->json(['ok' => false, 'error' => 'Customer name is too long.'], 400);
        }
        if (mb_strlen($phone) > 30) {
            return response()->json(['ok' => false, 'error' => 'Phone number is too long.'], 400);
        }

        // Take-out behaves like a tab: named, and owned by whoever is signed in.
        $order = app(\App\Services\Orders\OrderService::class)->openNamed($request->user(), 'take_out', $name, $phone ?: null, $guestCount);

        return response()->json(['ok' => true, 'order_id' => $order->id]);
    }
}
