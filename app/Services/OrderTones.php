<?php

namespace App\Services;

use App\Models\GuestBill;
use App\Models\OrderItem;

/** The gold / green colour of an order on every floor screen (see the rules below). */
final class OrderTones
{
    /**
     * Table colour overrides: "gold" while a guest bill is printed, "green" once the kitchen has bumped everything it was
     * sent. Whichever happened last wins, so a bill printed after the bump is gold and a bump after the bill turns it green.
     * Voiding the bill, or sending more food, takes the colour back.
     *
     * @param  list<int>  $orderIds
     * @return array<int, string> order id => gold|green
     */
    public static function for(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $billAt = GuestBill::whereIn('order_id', $orderIds)->where('status', 'active')->get(['order_id', 'printed_at'])
            ->groupBy('order_id')->map(fn ($g) => $g->max('printed_at'));
        $sent = OrderItem::whereIn('order_id', $orderIds)->whereNotNull('ticket_id')->where('is_modifier', false)->where('is_comment', false)->get(['order_id', 'status', 'served_at'])->groupBy('order_id');
        $out = [];
        foreach ($orderIds as $id) {
            $lines = $sent->get($id);
            $done = $lines && $lines->isNotEmpty() && $lines->every(fn ($l) => $l->status === 'served');
            $servedAt = $done ? $lines->max('served_at') : null;
            $bill = $billAt->get($id);
            if ($bill && ! ($done && $servedAt && $servedAt->gte($bill))) {
                $out[$id] = 'gold';
            } elseif ($done) {
                $out[$id] = 'green';
            }
        }

        return $out;
    }
}
