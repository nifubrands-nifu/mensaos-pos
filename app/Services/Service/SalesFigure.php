<?php

namespace App\Services\Service;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Orders\TotalsService;

/**
 * Personal sales figure for a waiter today, rounded DOWN to the configured step (100) so it motivates without exposing
 * exact takings. basis "order": totals of the orders they own; basis "item": the lines they rang up (before discounts).
 * Callers decide who may see it (F_VPSD); this class never checks.
 */
class SalesFigure
{
    public function today(int $staffId): int
    {
        $from = now()->startOfDay();
        $cents = config('pos.sales_figure.basis', 'order') === 'item'
            ? $this->byItem($staffId, $from)
            : $this->byOrder($staffId, $from);
        $step = max(1, (int) config('pos.sales_figure.round_down_to', 100)) * 100;

        return intdiv($cents, $step) * ($step / 100);
    }

    private function byOrder(int $staffId, $from): int
    {
        $sum = 0;
        $totals = app(TotalsService::class);
        Order::where('waiter_id', $staffId)->where('opened_at', '>=', $from)->whereNotIn('status', ['held'])->with(['items', 'discounts'])->get()
            ->each(function (Order $o) use (&$sum, $totals) {
                $sum += TotalsService::cents($totals->forOrder($o)['total']);
            });

        return $sum;
    }

    private function byItem(int $staffId, $from): int
    {
        return (int) OrderItem::where('created_by_staff_id', $staffId)->where('created_at', '>=', $from)->where('is_modifier', false)->where('is_comment', false)->get(['qty', 'unit_price'])
            ->sum(fn ($i) => (int) round($i->qty * TotalsService::cents($i->unit_price)));
    }
}
