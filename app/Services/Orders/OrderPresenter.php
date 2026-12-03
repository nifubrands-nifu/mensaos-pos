<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use Illuminate\Support\Collection;

/** The one JSON shape for a full order. The Order Screen renders exactly this. */
class OrderPresenter
{
    public function __construct(private readonly TotalsService $totals, private readonly AdjustmentService $adjustments, private readonly PricingService $pricing) {}

    public function present(Order $order, ?Staff $viewer = null): array
    {
        $order->load(['items', 'guests', 'discounts', 'waiter:id,name', 'table:id,label,section_id']);
        $totals = $this->totals->forOrder($order);

        /** @var Collection<int, OrderItem> $items */
        $items = $order->items;
        $mods = $items->where('is_modifier', true)->groupBy('parent_id');

        $useCourses = ItemEntry::coursesEnabled($order);
        $relative = (bool) config('pos.show_relative_modifier_qty', true);

        $lines = $items->reject(fn (OrderItem $i) => $i->is_modifier)->map(function (OrderItem $i) use ($mods, $totals, $useCourses, $relative) {
            $children = $mods->get($i->id) ?? collect();
            $options = $children->whereNotNull('option_id');
            $containers = $children->whereNull('option_id')->whereNotNull('ingredient_id');
            $t = $totals['lines'][$i->id] ?? null;

            return [
                'id' => $i->id,
                'item_id' => $i->item_id,
                'guest' => $i->guest_number,
                'course' => $i->course,
                'course_no' => $useCourses ? $i->course_no : null,
                'course_name' => $useCourses ? ItemEntry::courseName($i->course_no) : null,
                'name' => $i->name,
                'size' => $i->size_name,
                'qty' => (float) $i->qty,
                'unit_price' => number_format($i->unit_price, 2, '.', ''),
                'line_total' => $t['line_total'] ?? '0.00',
                'discount' => $t['discount'] ?? '0.00',          // what discounts and flyers take off this line
                'discounted' => $t['discounted'] ?? false,
                'flyer' => $t['flyer'] ?? false,
                'price_list_override' => $i->price_list_override_id,
                'state' => $i->status,
                'sent_at' => $i->sent_at?->toIso8601String(),
                'minutes_since_sent' => $i->sent_at && $i->status !== 'served'
                    ? max(0, (int) $i->sent_at->diffInMinutes(now())) : null,
                'is_comment' => $i->is_comment,
                'parent_id' => $i->is_comment ? $i->parent_id : null,   // the item a note belongs to
                'split_item_id' => $i->split_item_id,
                'is_split' => $i->is_split,
                // Splitting one serving among guests is a later phase; a half-and-half item can never be.
                'can_split_among_guests' => ! $i->is_split && $i->entry_source === null && ! $i->mix_group_id && ! $i->is_comment,
                'weighed' => $i->entry_source !== null,
                'gross_qty' => $i->gross_qty,
                'entry_source' => $i->entry_source,
                'containers' => $containers->map(fn (OrderItem $c) => ['name' => $c->name, 'count' => (int) $c->qty])->values()->all(),
                'mix' => $i->mix_group_id ? ['group' => $i->mix_group_id, 'ratio' => $i->mix_ratio] : null,
                'modifiers' => $options->map(fn (OrderItem $m) => [
                    'id' => $m->id, 'option_id' => $m->option_id, 'name' => $m->name,
                    'qty' => (float) $m->qty, 'default_qty' => (int) $m->default_qty, 'half' => (int) $m->half,
                    'label' => ItemEntry::label($m, $relative),
                    'price' => TotalsService::fmt((int) round(TotalsService::cents($m->unit_price) * max(0, (float) $m->qty - (float) $m->default_qty) * ($m->half ? 0.5 : 1))),
                ])->values()->all(),
            ];
        })->values()->all();

        $adj = $this->adjustments->present($order, $totals);
        $isOwner = $viewer && (int) $viewer->id === (int) $order->waiter_id;
        $canEdit = $order->isEditable() && $viewer && ($isOwner || $viewer->hasPermission('F_AOT'));

        return [
            'id' => $order->id,
            'type' => $order->order_type,
            'status' => $order->status,
            'revision' => $order->revision,
            'top_priority' => $order->top_priority,
            'table' => $order->table ? ['id' => $order->table->id, 'label' => $order->table->label] : null,
            'tab_name' => $order->tab_name,
            'customer_phone' => $order->customer_phone,
            'waiter' => ['id' => $order->waiter_id, 'name' => $order->waiter?->name],
            'guest_count' => $order->guest_count,
            'guests' => $order->guests->map(fn ($g) => ['n' => $g->sequence_no, 'name' => $g->display_name])->values()->all(),
            'discount_pct' => $order->adjustmentPct(-1),     // summary of the order-level percentage rows
            'surcharge_pct' => $order->adjustmentPct(1),
            'opened_at' => $order->opened_at?->toIso8601String(),
            'items' => $lines,
            'totals' => collect($totals)->except(['lines', 'row_amounts'])->all(),
            'payment' => \App\Services\Payments\PaymentSummary::for($order, $totals),
            'adjustments' => $adj['rows'],
            'bindings' => $adj['bindings'],
            'pricing' => $this->pricingFor($order, $viewer),
            'permissions' => $viewer ? [
                'discount' => $viewer->hasPermission('F_ID'), 'take_payment' => $viewer->hasPermission('PAYMENT_TAKE'), 'guest_card' => $viewer->hasPermission('F_IDGC'),
                'card_number' => $viewer->hasPermission('F_IDCN'), 'split_bill' => $viewer->hasPermission('ORDER_SPLIT'), 'price_schedule' => $viewer->hasPermission('F_IPS'),
            ] : [],
            'can_edit' => $canEdit,
            'tables' => \App\Services\Orders\OrderTables::ids($order),
            'guest_bills' => \App\Models\GuestBill::where('order_id', $order->id)->where('status', 'active')->get()
                ->map(fn ($b) => ['id' => $b->id, 'guests' => $b->guest_numbers, 'total' => $b->total, 'paid' => \App\Services\Orders\TotalsService::fmt(\App\Services\Orders\GuestBillService::paidCents($b)),
                    'balance' => \App\Services\Orders\TotalsService::fmt(max(0, \App\Services\Orders\TotalsService::cents($b->total) - \App\Services\Orders\GuestBillService::paidCents($b)))])->values()->all(),
            'merged_into' => $order->merged_into_order_id,
            'split_from' => $order->split_from_order_id,
            // What this kind of order can do at all (hard gates, not hidden buttons).
            'capabilities' => [
                'comments' => $order->order_type !== 'quick_service',
                'split_items' => $order->order_type !== 'quick_service',
                'transfer' => $order->order_type !== 'quick_service',
                'guests' => (bool) config('pos.show_guests', true) && $order->order_type !== 'quick_service',
            ],
            'courses' => $useCourses ? [
                'names' => config('pos.courses.names'), 'max' => (int) config('pos.courses.max', 4), 'fired' => (int) $order->fired_course, 'fired_by_guest' => (object) array_map('intval', (array) ($order->fired_courses ?? [])),
            ] : null,
            'settings' => [
                'use_courses' => \App\Services\Orders\ServiceRules::coursesOn(),
                'fractional_quantity' => config('pos.fractional_quantity', 'in_use'),
                'relative_modifier_qty' => $relative,
                'currency' => config('pos.currency', 'KES'),
                'currency_symbol' => config('pos.currency_symbol', 'KSh'),
            ],
        ];
    }

    /** Price-list controls: only when the viewer may use them and a list changed recently (or the order already uses one). */
    private function pricingFor(Order $order, ?Staff $viewer): array
    {
        $c = $this->pricing->controls($order);

        return [
            'visible' => $c['visible'] && $viewer && $viewer->hasPermission('F_IPS'),
            'offschedule' => $c['offschedule'],
            'lists' => $c['lists'],
        ];
    }
}
