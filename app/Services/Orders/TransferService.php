<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\GuestBill;
use App\Models\Order;
use App\Models\OrderGuest;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Transfers and merges (Order Guide §4, §16, §17, §18). Everything is the same re-parenting
 * primitive (OrderMover) with different targets and different permission sets (Authorization).
 * Nothing moves once a guest bill is printed: void it first.
 */
class TransferService
{
    public function __construct(private readonly OrderMover $mover, private readonly Authorization $auth) {}

    // ------------------------------------------------------------------ guards

    private function assertTransferable(Order $order): void
    {
        if ($order->status === 'guest_bill_printed' || GuestBill::where('order_id', $order->id)->where('status', 'active')->exists()) {
            throw new ApiException('A guest bill is printed for this order. Void it first (F_CCB).', 'GUEST_BILL_PRINTED', 409);
        }
    }

    /** Money already taken belongs to the order it was taken on. Moving items or combining after a part payment would orphan it or make the guest pay twice. */
    private function assertNoPaymentsTaken(Order $order, string $what): void
    {
        if (\App\Models\Payment::paidCents($order->id) > 0) {
            throw new ApiException("A payment was already taken on this order, so $what. Finish paying it, or refund the payment first.", 'PAYMENTS_TAKEN', 409);
        }
    }

    private function assertNotQuick(Order $order, string $what): void
    {
        if ($order->order_type === 'quick_service') {
            throw new ApiException("$what is not available on a Quick Receipt.", 'CAPABILITY_UNAVAILABLE', 422);
        }
    }

    private function hasSent(Order $order): bool
    {
        return OrderItem::where('order_id', $order->id)->where('status', '!=', OrderItem::NEW)->exists();
    }

    private function mayEdit(Order $order, Staff $actor): bool
    {
        return (int) $order->waiter_id === (int) $actor->id || $actor->hasPermission('F_AOT');
    }

    // ------------------------------------------------------------------ whole order

    public function waiter(Order $order, Staff $actor, int $toWaiterId, ?string $pin): void
    {
        $this->assertTransferable($order);
        $to = $this->eligibleWaiter($toWaiterId);
        if ((int) $order->waiter_id === $to->id) {
            throw new ApiException('That is already this order\'s waiter.', 'BAD_REQUEST', 422);
        }
        $authBy = $this->auth->require($actor, ['F_COW'], $pin, 'transfer an order to another waiter');
        $from = $order->waiter_id;
        $order->update(['waiter_id' => $to->id]);

        AuditLogger::log(AuditEvents::ORDER_TRANSFERRED, $order->id, [
            'type' => 'waiter', 'from_waiter' => $from, 'to_waiter' => $to->id, 'permissions' => ['F_COW'],
        ], $authBy?->id);
    }

    public function table(Order $order, Staff $actor, int $tableId, ?string $pin, ?int $toWaiterId = null): void
    {
        $this->assertTransferable($order);
        $this->assertNotQuick($order, 'Changing the table');
        if ($order->order_type !== 'table') {
            throw new ApiException('Only a table order has a table to change. Convert the tab to a table order instead.', 'BAD_REQUEST', 422);
        }
        $ids = OrderTables::ids($order);
        if (in_array($tableId, $ids, true) && count($ids) > 1) {
            throw new ApiException('Orders are not moved between the tables of their own group. Edit the group, or pick a different table.', 'TRANSFER_WITHIN_GROUP', 422);
        }
        if ($ids === [$tableId]) {
            throw new ApiException('The order is already on that table.', 'BAD_REQUEST', 422);
        }

        $codes = $this->hasSent($order) ? ['F_CMP'] : [];
        $to = null;
        if ($toWaiterId !== null && $toWaiterId !== (int) $order->waiter_id) {
            $to = $this->eligibleWaiter($toWaiterId);
            $codes = array_merge($codes, ['F_COW', 'F_AOT']);
        }
        $authBy = $codes ? $this->auth->require($actor, $codes, $pin, 'change the table') : null;

        $from = $ids;
        OrderTables::assign($order, [$tableId]);   // a single table: any group dissolves
        $fromWaiter = $order->waiter_id;
        $to && $order->update(['waiter_id' => $to->id]);

        AuditLogger::log(AuditEvents::ORDER_TRANSFERRED, $order->id, [
            'type' => $to ? 'table_and_waiter' : 'table', 'from_tables' => $from, 'to_tables' => [$tableId],
            'from_waiter' => $fromWaiter, 'to_waiter' => $to?->id ?? $fromWaiter, 'permissions' => $codes,
        ], $authBy?->id);
    }

    /** Replaces the group of tables on an order ("Choose Several", edited later). */
    public function setTables(Order $order, Staff $actor, array $tableIds, ?string $pin): void
    {
        $this->assertTransferable($order);
        $this->assertNotQuick($order, 'Changing the tables');
        if ($order->order_type !== 'table') {
            throw new ApiException('Only a table order has tables.', 'BAD_REQUEST', 422);
        }
        $from = OrderTables::ids($order);
        $authBy = $this->hasSent($order) ? $this->auth->require($actor, ['F_CMP'], $pin, 'change the tables') : null;
        OrderTables::assign($order, $tableIds);

        AuditLogger::log(AuditEvents::TABLES_CHANGED, $order->id, ['from_tables' => $from, 'to_tables' => OrderTables::ids($order)], $authBy?->id);
    }

    /** Tab <-> table order: a type change; the order id, items and guests carry over untouched. */
    public function convert(Order $order, Staff $actor, string $to, ?int $tableId, ?string $tabName, ?string $pin): void
    {
        $this->assertTransferable($order);
        $this->assertNotQuick($order, 'Converting');
        if (! in_array($order->order_type, ['tab', 'table'], true)) {
            throw new ApiException('Only a tab or a table order can be converted.', 'BAD_REQUEST', 422);
        }
        $codes = $this->hasSent($order) ? ['F_CMP'] : [];
        $authBy = $codes ? $this->auth->require($actor, $codes, $pin, 'convert an order') : null;

        if ($to === 'table') {
            if ($order->order_type !== 'tab') {
                throw new ApiException('This is already a table order.', 'BAD_REQUEST', 422);
            }
            if (! $tableId) {
                throw new ApiException('Give the table number.', 'BAD_REQUEST', 422);
            }
            $order->update(['order_type' => 'table']);
            OrderTables::assign($order, [$tableId]);
        } elseif ($to === 'tab') {
            if ($order->order_type !== 'table') {
                throw new ApiException('This is already a tab.', 'BAD_REQUEST', 422);
            }
            if (! $tabName || mb_strlen(trim($tabName)) < 1) {
                throw new ApiException('Name the tab.', 'BAD_REQUEST', 422);
            }
            OrderTables::release($order);
            DB::table('order_tables')->where('order_id', $order->id)->delete();
            $order->update(['order_type' => 'tab', 'tab_name' => mb_substr(trim($tabName), 0, 80), 'table_id' => null]);
        } else {
            throw new ApiException('Convert to table or tab.', 'BAD_REQUEST', 422);
        }

        AuditLogger::log(AuditEvents::ORDER_CONVERTED, $order->id, ['to' => $to, 'table_id' => $tableId, 'tab_name' => $tabName], $authBy?->id);
    }

    // ------------------------------------------------------------------ selected items

    /**
     * Moves chosen items (or whole guests) into a new order, optionally under another waiter and/or on another table.
     * Without a table the new order stays linked to the same table (both can later be moved independently).
     */
    public function itemsToNewOrder(Order $src, Staff $actor, array $lineIds, array $guests, ?int $toWaiterId, ?int $toTableId, ?string $pin): Order
    {
        $this->assertTransferable($src);
        $this->assertNotQuick($src, 'Moving items to another order');
        $this->assertNoPaymentsTaken($src, 'items cannot be moved off it');

        $codes = ['F_OMO'];
        $toWaiter = null;
        if ($toWaiterId !== null && $toWaiterId !== (int) $src->waiter_id) {
            $toWaiter = $this->eligibleWaiter($toWaiterId);
            $codes = array_merge($codes, ['F_COW', 'F_AOT']);
        }
        $authBy = $this->auth->require($actor, $codes, $pin, 'move items to a new order');

        $heads = $guests ? $this->mover->headsOfGuests($src, $guests) : $this->mover->heads($src, $lineIds);
        $new = $this->splitOff($src, $actor, $heads, $toWaiter?->id ?? $src->waiter_id, $toTableId, false);
        $guests && $this->mover->dropEmptyGuests($src, $guests);

        AuditLogger::log(AuditEvents::ITEMS_MOVED, $src->id, [
            'to_order' => $new->id, 'lines' => $heads->pluck('id')->all(), 'permissions' => $codes, 'to_waiter' => $new->waiter_id,
        ], $authBy?->id);
        if ($toWaiter) {
            AuditLogger::log(AuditEvents::ORDER_TRANSFERRED, $new->id, [
                'type' => 'items', 'from_order' => $src->id, 'from_waiter' => $src->waiter_id, 'to_waiter' => $toWaiter->id, 'permissions' => $codes,
            ], $authBy?->id);
        }

        return $new;
    }

    /** Creates the order that receives split-off lines and moves them in. No permission checks: callers did them. */
    public function splitOff(Order $src, Staff $actor, Collection $heads, ?int $waiterId, ?int $tableId, bool $isolate): Order
    {
        if ($heads->isEmpty()) {
            throw new ApiException('Select the items or guests to move.', 'BAD_REQUEST', 422);
        }
        $src->loadMissing('table');
        $type = $src->order_type;
        $attrs = ['waiter_id' => $waiterId ?? $src->waiter_id, 'status' => 'open', 'revision' => 1, 'guest_count' => 1, 'opened_at' => now(), 'split_from_order_id' => $src->id];

        if ($tableId !== null) {
            $type = 'table';
        }
        $new = Order::create($attrs + [
            'order_type' => $type, 'tab_name' => $type === 'tab' ? $this->uniqueSplitName($src) : null,
            'customer_phone' => $src->customer_phone,
        ]);

        if ($tableId !== null) {
            OrderTables::assign($new, [$tableId]);
        } elseif ($type === 'table') {
            // Same table, second order: linked for display, but only the original claims the table.
            DB::table('order_tables')->insert(['order_id' => $new->id, 'table_id' => $src->table_id, 'is_primary' => true, 'active_key' => null]);
            $new->update(['table_id' => $src->table_id]);
        }

        $this->mover->toOrder($src->loadMissing('table'), $new, $heads);
        $this->mover->dropEmptyGuests($src, $heads->pluck('guest_number')->unique()->all());

        AuditLogger::log(AuditEvents::ORDER_OPENED, $new->id, ['split_from' => $src->id, 'by' => $actor->id, 'isolated' => $isolate]);

        return $new;
    }

    public function itemsToOrder(Order $src, Staff $actor, array $lineIds, array $guests, int $destId, ?string $pin): Order
    {
        $this->assertTransferable($src);
        $this->assertNotQuick($src, 'Moving items to another order');
        $this->assertNoPaymentsTaken($src, 'items cannot be moved off it');
        $dest = Order::lockForUpdate()->find($destId) ?? throw new ApiException('Destination order not found.', 'NOT_FOUND', 404);
        $this->assertDestination($src, $dest, $actor);

        $codes = ['F_OMO'];
        if ((int) $dest->waiter_id !== (int) $src->waiter_id) {
            $codes = array_merge($codes, ['F_COW', 'F_AOT']);
        }
        $authBy = $this->auth->require($actor, $codes, $pin, 'move items to another order');

        $heads = $guests ? $this->mover->headsOfGuests($src, $guests) : $this->mover->heads($src, $lineIds);
        if ($heads->isEmpty()) {
            throw new ApiException('Select the items or guests to move.', 'BAD_REQUEST', 422);
        }
        $this->mover->toOrder($src, $dest, $heads);
        $this->mover->dropEmptyGuests($src, $heads->pluck('guest_number')->unique()->all());
        $dest->increment('revision');

        AuditLogger::log(AuditEvents::ITEMS_MOVED, $src->id, ['to_order' => $dest->id, 'lines' => $heads->pluck('id')->all(), 'permissions' => $codes], $authBy?->id);

        return $dest->refresh();
    }

    // ------------------------------------------------------------------ merge

    /**
     * Folds $src into $dest. Blocked if either side has a printed guest bill; a manager must confirm
     * if either side was already sent to the kitchen. Customer bindings, discounts and price categories
     * are dropped from both sides.
     */
    public function merge(Order $src, Staff $actor, ?int $destOrderId, ?int $destTableId, ?string $managerPin): Order
    {
        $this->assertNotQuick($src, 'Combining orders');
        $dest = $destOrderId
            ? Order::lockForUpdate()->find($destOrderId)
            : Order::lockForUpdate()->find(DB::table('order_tables')->where('table_id', (int) $destTableId)->whereNotNull('active_key')->value('order_id'));
        if (! $dest) {
            throw new ApiException('There is no open order on that table.', 'NOT_FOUND', 404);
        }
        if ($dest->id === $src->id) {
            throw new ApiException('Choose a different order to combine with.', 'BAD_REQUEST', 422);
        }
        $this->assertDestination($src, $dest, $actor);
        $this->assertNotQuick($dest, 'Combining orders');
        $this->assertNoPaymentsTaken($src, 'it cannot be combined into another order');

        $blocked = fn (Order $o) => $o->status === 'guest_bill_printed' || GuestBill::where('order_id', $o->id)->where('status', 'active')->exists();
        if ($blocked($src) || $blocked($dest)) {
            throw new ApiException('A guest bill is printed on one of these orders. Void it first (F_CCB); orders with a printed bill cannot be combined.', 'MERGE_BLOCKED', 409);
        }

        // Combining tables is its own right (ORDER_MERGE, or a PIN from someone who holds it); orders already sent to the kitchen also need a manager.
        $authBy = $this->auth->require($actor, ['ORDER_MERGE'], $managerPin, 'combine tables or orders');
        $authBy = ($this->hasSent($src) || $this->hasSent($dest)) ? $this->auth->requireManager($actor, $managerPin, 'combine orders that were already sent') : $authBy;

        $heads = OrderItem::where('order_id', $src->id)->where('is_modifier', false)->get();
        $src->loadMissing('table');
        $this->mover->toOrder($src, $dest, $heads);
        $this->mover->clearAdjustments($dest);
        $this->mover->clearAdjustments($src);
        app(AdjustmentService::class)->sync($dest);   // the destination may owe a fresh service charge
        $dest->increment('revision');

        $src->update(['status' => 'cancelled', 'closed_at' => now(), 'close_reason' => 'Merged into order #'.$dest->id, 'merged_into_order_id' => $dest->id, 'closed_by_staff_id' => $actor->id]);
        OrderTables::release($src);

        AuditLogger::log(AuditEvents::ORDERS_MERGED, $src->id, [
            'source_order' => $src->id, 'destination_order' => $dest->id, 'lines' => $heads->count(),
        ], $authBy?->id, null, ['entity_type' => 'order', 'entity_id' => $dest->id]);

        return $dest->refresh();
    }

    private function assertDestination(Order $src, Order $dest, Staff $actor): void
    {
        if ($dest->id === $src->id) {
            throw new ApiException('Choose a different order.', 'BAD_REQUEST', 422);
        }
        if (! $dest->isEditable()) {
            throw new ApiException($dest->status === 'guest_bill_printed' ? 'A guest bill is printed on the destination order.' : 'The destination order is not open.', 'DESTINATION_NOT_OPEN', 409);
        }
        if (\App\Models\Payment::hasPending($dest->id)) {
            throw new ApiException('A payment is waiting for the guest on the destination order. Finish or cancel it first.', 'PAYMENT_PENDING', 409);
        }
        if (! $this->mayEdit($dest, $actor)) {
            throw new ApiException("You can't change another server's order (F_AOT).", 'FORBIDDEN', 403);
        }
    }

    // ------------------------------------------------------------------ pickers

    private function eligibleWaiter(int $id): Staff
    {
        $to = Staff::where('is_active', true)->find($id);
        if (! $to || ! $to->hasPermission('F_CHO') || ! app(AttendanceService::class)->hasActiveSession($to->id)) {
            throw new ApiException('That employee is not clocked in or cannot open orders (F_CHO).', 'WAITER_NOT_ELIGIBLE', 422);
        }

        return $to;
    }

    /** What the transfer dialogs offer: eligible waiters, free tables, and orders items can be merged into. */
    public function targets(Order $order, Staff $actor): array
    {
        $att = app(AttendanceService::class);
        $waiters = Staff::where('is_active', true)->orderBy('name')->get()
            ->filter(fn (Staff $s) => $s->hasPermission('F_CHO') && $att->hasActiveSession($s->id))
            ->map(fn (Staff $s) => ['id' => $s->id, 'name' => $s->name])->values()->all();

        $tables = RestaurantTable::orderBy('section_id')->orderBy('label')->get()->map(fn ($t) => [
            'id' => $t->id, 'label' => $t->label, 'section_id' => $t->section_id,
            'free' => OrderTables::isFree($t->id, $order->id),
            'in_group' => in_array($t->id, OrderTables::ids($order), true),
        ])->all();

        $orders = Order::with(['table:id,label', 'waiter:id,name'])->whereIn('status', Order::EDITABLE)
            ->where('id', '!=', $order->id)->orderBy('id')->get()
            ->filter(fn (Order $o) => $this->mayEdit($o, $actor))
            ->map(fn (Order $o) => [
                'id' => $o->id, 'type' => $o->order_type, 'table_label' => $o->table?->label, 'tab_name' => $o->tab_name,
                'waiter' => $o->waiter?->name, 'same_waiter' => (int) $o->waiter_id === (int) $order->waiter_id,
            ])->values()->all();

        return ['waiters' => $waiters, 'tables' => $tables, 'orders' => $orders];
    }

    /** "Tab (split)", then "Tab (split 2)"… so repeated splits never collide with a live tab. */
    private function uniqueSplitName(Order $src): string
    {
        $base = mb_substr($src->tab_name ?: 'Tab', 0, 60);
        $n = 1;
        do {
            $name = $base.($n === 1 ? ' (split)' : " (split $n)");
            $exists = Order::where('order_type', 'tab')->whereIn('status', \App\Models\Order::LIVE)
                ->whereRaw('lower(tab_name) = ?', [mb_strtolower($name)])->exists();
            $n++;
        } while ($exists && $n < 50);

        return $name;
    }
}
