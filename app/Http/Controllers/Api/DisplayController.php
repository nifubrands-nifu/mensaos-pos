<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Kitchen\DelcoSteps;
use App\Services\Kitchen\KitchenService;
use App\Services\Kitchen\KitchenSettings;
use App\Services\Orders\OrderPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Feeds for the customer display, which is for collection and delivery orders only.
 * current: the collection/delivery order this register touched last. welcome = nothing to show; building = items being added or waiting for payment;
 * progress = being prepared, on the steps the Back Office set. Dine-in, tab and quick-service orders are never shown. Only the signed-in employee's own orders.
 * board: every collection and delivery order in progress, by step, for a wall screen.
 */
class DisplayController extends Controller
{
    public function __construct(private readonly OrderPresenter $presenter) {}

    public function current(Request $request): JsonResponse
    {
        \App\Services\Devices\Hardware::noteSeen('display');
        $u = $request->user();
        $order = null;
        if ($request->filled('order')) {
            $order = Order::where('waiter_id', $u->id)->find((int) $request->query('order'));
        }
        $order ??= ($last = OrderItem::whereIn('order_id', Order::where('waiter_id', $u->id)->select('id'))->orderByDesc('id')->first()) ? Order::find($last->order_id) : null;

        app(KitchenService::class)->autoServe();
        if (! $order || ! DelcoSteps::kind($order)) {
            return response()->json(['ok' => true, 'state' => 'welcome']);
        }
        $p = $this->presenter->present($order, $u);
        $lines = array_values(array_filter($p['items'], fn ($l) => ! $l['is_comment']));
        $view = [
            'id' => $order->id, 'number' => (string) $order->id, 'currency_symbol' => $p['settings']['currency_symbol'] ?? '',
            'lines' => array_map(fn ($l) => ['name' => $l['name'], 'size' => $l['size'], 'qty' => $l['qty'], 'line_total' => $l['line_total'], 'modifiers' => array_column($l['modifiers'], 'label')], $lines),
            'adjustments' => array_map(fn ($a) => ['label' => $a['label'] ?? $a['kind'], 'sign' => $a['sign'], 'amount' => $a['amount']], array_values(array_filter($p['adjustments'] ?? [], fn ($a) => (float) $a['amount'] > 0))),
            'subtotal' => $p['totals']['subtotal'], 'total' => $p['totals']['total'], 'tax' => $p['totals']['tax'] ?? null,
            'taxes' => array_map(fn ($x) => ['label' => trim($x['name'].' '.rtrim(rtrim(number_format((float) $x['rate'], 2), '0'), '.').'%').($x['inclusive'] ? ' (incl.)' : ''), 'amount' => $x['amount']], (array) ($p['totals']['taxes'] ?? [])),
            'paid' => $p['payment']['paid'], 'balance' => $p['payment']['balance'],
        ];

        if ($order->isLive()) {
            return response()->json(['ok' => true, 'state' => $lines ? 'building' : 'welcome', 'order' => $view]);
        }
        // A finished sale stays up for a while so the guest can follow the kitchen.
        $st = app(DelcoSteps::class)->state($order);
        $hold = KitchenSettings::get()['display_hold_seconds'];
        $last = OrderItem::where('order_id', $order->id)->max('served_at');
        if ($lines && $order->status === 'closed' && (! $st['finished'] || ($last && \Illuminate\Support\Carbon::parse($last)->gt(now()->subSeconds($hold))))) {
            return response()->json(['ok' => true, 'state' => 'progress', 'order' => $view, 'progress' => ['steps' => $st['steps'], 'current' => $st['current'], 'current_name' => $st['current_name'], 'finished' => $st['finished'],
                'step' => $st['current'], 'step_no' => $st['current_index'] + 1]]);
        }

        return response()->json(['ok' => true, 'state' => 'welcome']);
    }

    /** Every collection, delivery and quick service order in progress, with its step. */
    public function board(): JsonResponse
    {
        app(KitchenService::class)->autoServe();

        return response()->json(['ok' => true] + app(DelcoSteps::class)->board());
    }
}
