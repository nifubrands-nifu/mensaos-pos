<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use App\Services\OpenOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TabController extends Controller
{
    public function index(): JsonResponse
    {
        $all = OpenOrders::fetch(['order_type' => ['tab', 'quick_service'], 'include_held' => true]);
        $tones = \App\Services\OrderTones::for($all->pluck('id')->all());
        $byWaiter = $all->groupBy('waiter_id');

        $waiters = OpenOrders::waitersFor(['tab', 'quick_service'])->map(fn ($w) => [
            'id' => $w->id,
            'name' => $w->name,
            'tabs' => ($byWaiter[$w->id] ?? collect())->map(fn ($o) => ['tab_name' => $o['tab_name'] ?? 'Quick service #'.$o['id']] + OpenOrders::card($o, $tones))->values(),
        ])->values();

        return response()->json(['ok' => true, 'waiters' => $waiters]);
    }

    public function store(Request $request): JsonResponse
    {
        $tabName = trim((string) $request->input('tab_name', ''));
        $guestCount = max(1, (int) $request->input('guest_count', 1));

        if ($tabName === '') {
            return response()->json(['ok' => false, 'error' => 'Tab name is required.'], 400);
        }
        if (mb_strlen($tabName) > 60) {
            return response()->json(['ok' => false, 'error' => 'Tab name is too long.'], 400);
        }

        $taken = \App\Models\Order::where('order_type', 'tab')->whereIn('status', \App\Models\Order::LIVE)
            ->whereRaw('lower(tab_name) = ?', [mb_strtolower($tabName)])->exists();
        if ($taken) {
            return response()->json(['ok' => false, 'error' => 'There is already an open tab with that name.', 'code' => 'TAB_NAME_TAKEN'], 409);
        }

        // waiter_id always comes from the session, never from client input.
        $order = app(\App\Services\Orders\OrderService::class)->openNamed($request->user(), 'tab', $tabName, null, $guestCount);

        return response()->json(['ok' => true, 'order_id' => $order->id]);
    }
}
