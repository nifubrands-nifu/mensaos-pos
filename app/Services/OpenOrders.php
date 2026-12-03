<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\Order;
use App\Models\Section;
use App\Services\Orders\TotalsService;
use App\Models\Staff;
use Illuminate\Support\Collection;

/**
 * Shared "what's open right now" queries, used by the Floor Plan, All Tables,
 * By Waiter, Tabs and Take-out endpoints so they can never disagree about
 * what "open" or "flagged/urgent" means.
 */
class OpenOrders
{
    /**
     * Every open order (optionally one order type / one waiter), each with
     * its items, a computed `minutes_open`, `subtotal` and traffic-light `status`.
     *
     * @param  array{order_type?: string|array, waiter_id?: int, include_held?: bool}  $opts
     * @return Collection<int, array<string, mixed>>
     */
    public static function fetch(array $opts = []): Collection
    {
        $query = Order::query()
            ->with(['waiter:id,name', 'table:id,label,section_id', 'items', 'discounts'])
            ->whereIn('status', ! empty($opts['include_held']) ? Order::LIVE : array_values(array_diff(Order::LIVE, ['held'])))
            ->orderBy('opened_at');

        if (! empty($opts['waiter_id'])) {
            $query->where('waiter_id', $opts['waiter_id']);
        }
        if (! empty($opts['order_type'])) {
            $query->whereIn('order_type', (array) $opts['order_type']);
        }

        $totals = app(TotalsService::class);
        $sections = Section::get(['id', 'flag_minutes', 'urgent_minutes'])->keyBy('id');

        return $query->get()->map(function (Order $order) use ($totals, $sections) {
            $items = $order->items->map(fn ($i) => $i->toArray())->all();
            $minutesOpen = max(0, (int) $order->opened_at->diffInMinutes(now()));

            $row = [
                'id' => $order->id,
                'order_type' => $order->order_type,
                'table_id' => $order->table_id,
                'tab_name' => $order->tab_name,
                'customer_phone' => $order->customer_phone,
                'guest_count' => $order->guest_count,
                'discount_pct' => $order->adjustmentPct(-1),
                'surcharge_pct' => $order->adjustmentPct(1),
                'opened_at' => $order->opened_at->format('Y-m-d H:i:s'),
                'minutes_open' => $minutesOpen,
                'waiter_id' => $order->waiter_id,
                'waiter_name' => $order->waiter?->name,
                'table_label' => $order->table?->label,
                'section_id' => $order->table?->section_id,
                'items' => $items,
            ];
            $calc = $totals->forOrder($order);
            $row['subtotal'] = (float) $calc['subtotal'];
            $row['total'] = (float) $calc['total'];
            $row['top_priority'] = $order->top_priority;
            $row['issues'] = self::issues($row, $sections->get($row['section_id']));
            $row['status'] = $order->status === 'held' ? 'held' : self::status($row, $sections->get($row['section_id']));

            return $row;
        });
    }

    /**
     * Plain-language reasons an order needs attention (shown in the table detail panel).
     *
     * @return list<string>
     */
    public static function issues(array $order, ?Section $section = null): array
    {
        $out = [];
        $urgent = $section?->urgent_minutes ?? config('pos.table_urgent_minutes');
        $flag = $section?->flag_minutes ?? config('pos.table_flag_minutes');
        $mins = $order['minutes_open'];
        $lines = array_filter($order['items'], fn ($i) => ! $i['is_modifier'] && empty($i['is_comment']));

        if ($lines && $mins >= $urgent) {
            $out[] = "Open for $mins min, over the urgent limit of $urgent min.";
        } elseif ($lines && $mins >= $flag) {
            $out[] = "Open for $mins min (flagged after $flag min).";
        }

        $cookLimit = (int) config('pos.cook_flag_minutes', 25);
        $late = array_filter($lines, fn ($i) => in_array($i['status'], ['queued', 'cooking'], true)
            && ! empty($i['sent_at']) && \Illuminate\Support\Carbon::parse($i['sent_at'])->diffInMinutes(now()) >= $cookLimit);
        if ($late) {
            $n = count($late);
            $out[] = "$n item".($n === 1 ? '' : 's')." sent to the kitchen more than $cookLimit min ago and not served.";
        }

        $unsent = array_filter($lines, fn ($i) => $i['status'] === 'new');
        if ($unsent) {
            $n = count($unsent);
            $out[] = "$n item".($n === 1 ? '' : 's').' not yet sent to the kitchen.';
        }
        if (! empty($order['top_priority'])) {
            $out[] = 'Marked Top Priority for the kitchen.';
        }

        return $out;
    }

    /** Traffic-light status for a single open order. */
    public static function status(array $order, ?Section $section = null): string
    {
        if (empty($order['items'])) {
            return 'idle'; // opened but nothing ordered yet
        }
        // A section can set its own thresholds (a slow-dining terrace vs. a fast bar).
        $urgent = $section?->urgent_minutes ?? config('pos.table_urgent_minutes');
        $flag = $section?->flag_minutes ?? config('pos.table_flag_minutes');
        if ($order['minutes_open'] >= $urgent) {
            return 'urgent';
        }
        if ($order['minutes_open'] >= $flag) {
            return 'flagged';
        }

        return 'occupied';
    }

    /**
     * Clocked-in staff (an open attendance session), plus anyone with an open order of $orderType — so
     * someone who clocked out mid-service doesn't vanish with orders running.
     */
    public static function waitersFor(string|array $orderType): Collection
    {
        return Staff::query()
            ->where(function ($q) use ($orderType) {
                // Clocked-in staff, plus anyone (even a since-deactivated employee) who still has a live order: it must not vanish from the boards.
                $q->where(fn ($c) => $c->where('is_active', true)->whereIn('id', AttendanceSession::query()
                    ->select('staff_id')
                    ->whereNull('clock_out_at')))
                    ->orWhereIn('id', Order::query()
                        ->select('waiter_id')
                        ->whereIn('status', Order::LIVE)
                        ->whereIn('order_type', (array) $orderType));
            })
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * The fields every card screen (By Waiter, Tabs, Take-out) shows for an order.
     *
     * @param  array<int, string>  $tones  OrderTones::for() result
     * @return array<string, mixed>
     */
    public static function card(array $o, array $tones): array
    {
        $lines = array_filter($o['items'], fn ($i) => ! $i['is_modifier'] && empty($i['is_comment']));

        return [
            'order_id' => $o['id'], 'opened_at' => $o['opened_at'], 'minutes_open' => $o['minutes_open'], 'status' => $o['status'],
            'tone' => $tones[$o['id']] ?? null, 'guest_count' => $o['guest_count'] ?? null, 'item_count' => count($lines),
            'issues' => $o['issues'] ?? [], 'items' => self::compactItems($o['items']), 'total' => round($o['subtotal'], 2), 'waiter_id' => $o['waiter_id'],
        ];
    }

    /** Maps an order's items to the compact shape the grid views use. */
    public static function compactItems(array $items): array
    {
        return array_map(fn ($i) => [
            'qty' => $i['qty'] == (int) $i['qty'] ? (int) $i['qty'] : (float) $i['qty'],
            'name' => $i['name'],
            'is_modifier' => (bool) $i['is_modifier'],
            'is_comment' => ! empty($i['is_comment']),
        ], $items);
    }
}
