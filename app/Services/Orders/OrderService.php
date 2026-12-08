<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Catalog\Item;
use App\Models\DeletionReason;
use App\Models\Order;
use App\Models\OrderGuest;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\RestaurantTable;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Catalog\PriceResolver;
use App\Support\AuditEvents;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Every change to an order goes through here. Rules enforced on the server,
 * never trusted from the browser: who may edit, what state allows it, price,
 * stock, modifier limits, optimistic concurrency (revision) and audit rows
 * written in the same transaction as the change they describe.
 */
class OrderService
{
    public function __construct(private readonly OrderPresenter $presenter) {}

    // ------------------------------------------------------------------ opening

    /** @param int[] $moreTables further tables for one order spanning several (Choose Several) */
    public function openTable(Staff $staff, int $tableId, int $guestCount, array $moreTables = []): Order
    {
        $table = RestaurantTable::find($tableId) ?? throw new ApiException('Table not found.', 'NOT_FOUND', 404);

        try {
            return DB::transaction(function () use ($staff, $table, $guestCount, $moreTables) {
                $order = $this->create([
                    'order_type' => 'table', 'table_id' => $table->id, 'active_table_id' => $table->id,
                    'waiter_id' => $staff->id,
                ], $guestCount);
                OrderTables::assign($order, array_merge([$table->id], $moreTables));

                AuditLogger::log(AuditEvents::ORDER_OPENED, $order->id, [
                    'table_id' => $table->id, 'table_label' => $table->label, 'guest_count' => $guestCount,
                    'tables' => OrderTables::ids($order),
                ]);

                return $order;
            });
        } catch (QueryException $e) {
            // The unique active_table_id index: someone else opened this table a moment ago.
            if (Order::where('active_table_id', $table->id)->exists()) {
                throw new ApiException('This table already has an open order.', 'TABLE_TAKEN', 409);
            }
            throw $e;
        }
    }

    /** Tab, take-out or Quick Receipt: no table. */
    public function openNamed(Staff $staff, string $type, ?string $name, ?string $phone, int $guestCount, ?string $channel = null): Order
    {
        $def = \App\Services\Sync\SyncConfig::orderTypeFor($type, $channel);
        if ($def && $def['requires_customer'] && trim((string) $name) === '' && trim((string) $phone) === '') {
            throw new ApiException($def['name'].' orders need a customer name or phone.', 'CUSTOMER_REQUIRED', 422);
        }

        return DB::transaction(function () use ($staff, $type, $name, $phone, $guestCount, $channel) {
            $order = $this->create([
                'order_type' => $type, 'tab_name' => $name, 'customer_phone' => $phone, 'waiter_id' => $staff->id,
            ], $guestCount, $channel);

            if ($type === 'tab') {
                AuditLogger::log(AuditEvents::TAB_CREATED, $order->id, ['tab_name' => $name, 'guest_count' => $guestCount]);
            } else {
                AuditLogger::log(AuditEvents::ORDER_OPENED, $order->id, ['type' => $type, 'name' => $name, 'guest_count' => $guestCount]);
            }

            return $order;
        });
    }

    private function create(array $attrs, int $guestCount, ?string $channel = null): Order
    {
        $guestCount = max(1, min(50, $guestCount));
        $def = \App\Services\Sync\SyncConfig::orderTypeFor((string) $attrs['order_type'], $channel);
        $order = Order::create($attrs + ['guest_count' => $guestCount, 'status' => 'open', 'revision' => 1, 'order_type_code' => $def['code'] ?? null]);
        for ($n = 1; $n <= $guestCount; $n++) {
            OrderGuest::create(['order_id' => $order->id, 'sequence_no' => $n]);
        }
        app(PricingService::class)->applyOrderTypeDefault($order);

        return $order;
    }

    // ----------------------------------------------------------------- mutating

    /**
     * Runs $change on the locked order inside one transaction if the caller's
     * revision is current and they may edit it, then bumps the revision.
     *
     * @param  Closure(Order): mixed  $change
     */
    public function mutate(int $orderId, ?int $revision, Staff $staff, Closure $change, bool $requireEditable = true): Order
    {
        return DB::transaction(function () use ($orderId, $revision, $staff, $change, $requireEditable) {
            $order = Order::lockForUpdate()->find($orderId) ?? throw new ApiException('Order not found.', 'NOT_FOUND', 404);

            $this->assertMayEdit($order, $staff);
            if ($requireEditable && ! $order->isEditable()) {
                throw new ApiException(
                    $order->status === 'held' ? 'This order is on hold. Resume it first.' : 'This order is no longer open.',
                    'ORDER_NOT_EDITABLE', 409
                );
            }
            if ($requireEditable && \App\Models\Payment::hasPending($order->id)) {
                throw new ApiException('A payment is waiting for the guest. Finish or cancel it before changing the order.', 'PAYMENT_PENDING', 409);
            }
            if ($revision !== null && $revision !== $order->revision) {
                throw new ApiException(
                    'This order was changed on another device. It has been reloaded, so check it and try again.',
                    'REVISION_CONFLICT', 409,
                    ['order' => $this->presenter->present($order, $staff)]
                );
            }

            $change($order);
            app(AdjustmentService::class)->sync($order);   // service charge and guest's-favour rounding follow the items
            $order->increment('revision');

            return $order->refresh();
        });
    }

    private function assertMayEdit(Order $order, Staff $staff): void
    {
        if ((int) $order->waiter_id !== (int) $staff->id && ! $staff->hasPermission('F_AOT')) {
            throw new ApiException("You can't change another server's order.", 'FORBIDDEN', 403);
        }
    }

    /** Messages the screen should show alongside the updated order (e.g. a course folded into the first). */
    public array $notices = [];

    /**
     * @param  array<string, mixed>  $in  item_id, qty, guest, size_id, modifiers|modifier_option_ids, course_no, split_item_id, weight, client_key
     */
    public function addItem(Order $order, Staff $staff, array $in): void
    {
        if (! empty($in['client_key'])) {
            if (OrderItem::withTrashed()->where('order_id', $order->id)->where('client_key', $in['client_key'])->exists()) {
                return; // a retry of a line that already landed: do nothing, never duplicate
            }
        }

        $entry = new ItemEntry;
        $item = $this->loadItem((int) $in['item_id']);
        $second = ! empty($in['split_item_id']) ? $this->secondHalf($item, (int) $in['split_item_id']) : null;

        [$qty, $weight] = $this->quantityFor($entry, $item, $in, $staff);
        $this->assertInStock($item, $second ? $qty * 0.5 : $qty);
        $second && $this->assertInStock($second, $qty * 0.5);

        [$unitPrice, $listId, $sizeName, $sizeId] = $this->price($item, $in['size_id'] ?? null, $second, $order);
        [$courseNo, $folded] = $entry->course($order, $item, isset($in['course_no']) ? (int) $in['course_no'] : null);
        $folded && $this->notices[] = 'That course is beyond the maximum, so the item was placed in the first course.';
        $rows = $entry->resolve($entry->groups(...array_filter([$item, $second])), $in, $sizeId, $item->scheme_code !== null);
        $guest = $this->guest($order, $in['guest'] ?? null);

        $line = OrderItem::create([
            'order_id' => $order->id, 'item_id' => $item->id, 'price_list_id' => $listId,
            'name' => $this->lineName($item, $second), 'size_name' => $sizeName, 'course' => $item->course, 'course_no' => $courseNo,
            'guest_number' => $guest, 'qty' => $qty, 'unit_price' => $unitPrice,
            'status' => OrderItem::NEW, 'client_key' => $in['client_key'] ?? null,
            'created_by_staff_id' => $staff->id, 'split_item_id' => $second?->id, 'is_split' => $second !== null,
            'gross_qty' => $weight['gross'] ?? null, 'entry_source' => $weight['source'] ?? null,
        ] + $this->scheduleOriginal($order, $item, $sizeId, $second, (float) $unitPrice));
        $entry->writeModifiers($line, $rows);
        $weight && $entry->writeContainers($line, $weight['containers']);
    }

    /**
     * A comment belongs to an item: it is stored as a child row of the item (like its modifiers), follows the item's guest and
     * course, goes to the kitchen with it, and is deleted with it. Without $itemId it attaches to the newest unsent item
     * (of $guest when given), which keeps older callers working.
     */
    public function addComment(Order $order, Staff $staff, string $text, ?int $guest, ?int $itemId = null): void
    {
        if ($order->order_type === 'quick_service') {
            throw new ApiException('Comments are not available on a Quick Receipt.', 'CAPABILITY_UNAVAILABLE', 422);
        }
        $heads = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false);
        if ($itemId !== null) {
            $line = (clone $heads)->find($itemId) ?? throw new ApiException('That item is not on this order.', 'NOT_FOUND', 404);
        } else {
            $line = (clone $heads)->where('status', OrderItem::NEW)->when($guest !== null, fn ($q) => $q->where('guest_number', $guest))->orderByDesc('id')->first()
                ?? throw new ApiException('Choose the item this note is for.', 'ITEM_REQUIRED', 422);
        }
        if ($line->status !== OrderItem::NEW) {
            throw new ApiException('That item was already sent to the kitchen. Notes go on items before they are sent.', 'ITEM_LOCKED', 409);
        }
        OrderItem::create([
            'order_id' => $order->id, 'parent_id' => $line->id, 'name' => mb_substr(trim($text), 0, 120), 'course' => $line->course, 'course_no' => $line->course_no,
            'guest_number' => $line->guest_number, 'qty' => 1, 'unit_price' => 0,
            'is_comment' => true, 'status' => OrderItem::NEW, 'created_by_staff_id' => $staff->id,
        ]);
    }

    /**
     * Changes an unsent line: quantity or weight, guest, size, modifiers, course,
     * the second half of a split item, the base item of a build-your-own, or a reset.
     *
     * @param  array<string, mixed>  $in
     */
    public function updateItem(Order $order, Staff $staff, int $lineId, array $in): void
    {
        $line = $this->line($order, $lineId);
        $onlyGuest = ! array_diff(array_keys($in), ['revision', 'guest', 'authorizer_pin']);
        if ($line->isSent() && ! $onlyGuest) {
            throw new ApiException('This item was already sent to the kitchen. Delete it (with a reason) and add it again.', 'ITEM_LOCKED', 409);
        }
        $entry = new ItemEntry;

        // Moving an item to another guest is allowed after sending: that is how an order is divided for payment.
        if (array_key_exists('guest', $in) && $in['guest'] !== null) {
            $mover = new OrderMover;
            $mover->toGuest($order, $mover->heads($order, [$line->id]), (int) $in['guest']);
            $line->refresh();
        }
        if ($line->isSent()) {
            return;
        }
        if (array_key_exists('course_no', $in) && $in['course_no'] !== null) {
            [$n, $folded] = $entry->course($order, $line->item_id ? Item::find($line->item_id) : null, (int) $in['course_no']);
            $folded && $this->notices[] = 'That course is beyond the maximum, so the item was placed in the first course.';
            $line->update(['course_no' => $n]);
            OrderItem::where('parent_id', $line->id)->update(['course_no' => $n]);
        }
        if (! $line->item_id) {
            return;
        }

        $item = $this->loadItem($line->item_id);
        $second = $line->split_item_id ? $this->loadItem($line->split_item_id) : null;
        $sizeId = $item->sizeScale?->sizes->firstWhere('name', $line->size_name)?->id;
        $reshape = false;
        $reset = ! empty($in['reset']);

        if ($reset) {
            $second = null;
            $sizeId = null;
            $reshape = true;
        }
        if (! empty($in['item_id']) && (int) $in['item_id'] !== (int) $item->id) {
            $new = $this->loadItem((int) $in['item_id']);
            if (! $item->scheme_code || $new->scheme_code !== $item->scheme_code || $new->size_scale_id !== $item->size_scale_id) {
                throw new ApiException('The base can only be swapped for another item of the same build-your-own kind.', 'SWAP_NOT_ALLOWED', 422);
            }
            $item = $new;
            $reshape = true;
        }
        if (array_key_exists('split_item_id', $in)) {
            $second = ! empty($in['split_item_id']) ? $this->secondHalf($item, (int) $in['split_item_id']) : null;
            $reshape = true;
        }
        if ($second && $second->id === $item->id) {
            $second = null;
        }
        if (array_key_exists('size_id', $in) && ! $reset) {
            $sizeId = $in['size_id'] ? (int) $in['size_id'] : null;
            $reshape = true;
        }

        // Quantity or weight.
        $qty = (float) $line->qty;
        if ($item->is_weighed) {
            if (isset($in['weight'])) {
                $w = $entry->weigh($in['weight'], $staff, $item);
                $entry->clearContainers($line);
                $entry->writeContainers($line, $w['containers']);
                $line->update(['qty' => $w['net'], 'gross_qty' => $w['gross'], 'entry_source' => $w['source']]);
                $qty = $w['net'];
            } elseif (array_key_exists('qty', $in)) {
                throw new ApiException('Weighed items take a weight, not a quantity.', 'WEIGHT_REQUIRED', 422);
            }
        } elseif (array_key_exists('qty', $in)) {
            $qty = $this->qty($in['qty'], $staff);
            $this->assertInStock($item, $second ? $qty * 0.5 : $qty, $line->id);
            $line->update(['qty' => $qty]);
        }

        $modsAsked = array_key_exists('modifiers', $in) || array_key_exists('modifier_option_ids', $in);
        if ($reshape || $modsAsked) {
            $groups = $entry->groups(...array_filter([$item, $second]));
            [$unit, $listId, $sizeName, $resolvedSize] = $this->price($item, $sizeId, $second, $order);
            $source = $reset ? [] : ($modsAsked ? $in : $entry->currentAsInput($line, $groups));
            $rows = $entry->resolve($groups, $source, $resolvedSize, $item->scheme_code !== null);

            $line->update([
                'item_id' => $item->id, 'split_item_id' => $second?->id, 'is_split' => $second !== null,
                'name' => $this->lineName($item, $second), 'unit_price' => $unit, 'price_list_id' => $listId, 'size_name' => $sizeName,
            ] + $this->scheduleOriginal($order, $item, $resolvedSize, $second, (float) $unit));
            $entry->clearModifiers($line);
            $entry->writeModifiers($line->refresh(), $rows);
        }
    }

    /**
     * Unsent lines are simply removed. Anything already sent needs F_DP (or a confirming PIN), a reason from
     * the configured list, a comment where that reason demands one and, where the reason writes stock off,
     * who bears the cost. All of it is kept on the soft-deleted line and in the audit log (Order Guide §19).
     *
     * @param  array{reason_code?: ?string, comment?: ?string, write_off?: ?array{type?: string, staff_id?: int}, authorizer_pin?: ?string}  $opts
     * @return array{cancel_job: ?PrintJob}
     */
    public function deleteItem(Order $order, Staff $staff, int $lineId, ?string $reason, array $opts = []): array
    {
        $line = $this->line($order, $lineId);
        $wasSent = $line->isSent();
        $authBy = null;
        $meta = [];
        $reasonText = $reason;
        $writesOff = false;

        if ($wasSent) {
            $authBy = (new Authorization)->require($staff, ['F_DP'], $opts['authorizer_pin'] ?? null, 'delete a sent item');

            if (! empty($opts['reason_code'])) {
                $r = DeletionReason::where('is_active', true)->find($opts['reason_code']) ?? throw new ApiException('Unknown deletion reason.', 'BAD_REASON', 422);
                $comment = trim((string) ($opts['comment'] ?? ''));
                if ($r->requires_comment && mb_strlen($comment) < 3) {
                    throw new ApiException("\"{$r->name}\" needs a comment.", 'COMMENT_REQUIRED', 422);
                }
                $writesOff = $r->writes_off_stock;
                $meta = ['delete_reason_code' => $r->code, 'delete_comment' => $comment !== '' ? mb_substr($comment, 0, 255) : null];
                if ($writesOff) {
                    $type = $opts['write_off']['type'] ?? null;
                    $allowed = ['house' => $r->allow_house, 'waiter' => $r->allow_waiter, 'employee' => $r->allow_employee];
                    if (! $type || ! ($allowed[$type] ?? false)) {
                        throw new ApiException('Choose who bears the cost of this write-off.', 'WRITE_OFF_REQUIRED', 422, ['allowed' => array_keys(array_filter($allowed))]);
                    }
                    $bearer = match ($type) {
                        'waiter' => (int) $order->waiter_id,
                        'employee' => (int) (\App\Models\Staff::where('is_active', true)->find($opts['write_off']['staff_id'] ?? 0)?->id
                            ?? throw new ApiException('Choose the employee who bears the cost.', 'WRITE_OFF_REQUIRED', 422)),
                        default => null,
                    };
                    $meta += ['write_off_type' => $type, 'cost_bearer_staff_id' => $bearer];
                }
                $reasonText = $r->name.($comment !== '' ? ': '.$comment : '');
            } elseif (! $reason || mb_strlen(trim($reason)) < 3) {
                throw new ApiException('A reason is required to delete an item that was already sent to the kitchen.', 'REASON_REQUIRED', 422);
            }
        }

        $before = ['name' => $line->name, 'qty' => $line->qty, 'unit_price' => $line->unit_price, 'state' => $line->status];

        // Stock: a still-queued line goes back unless the reason says it is waste; cooked food stays written off.
        $stock = new StockService;
        if ($wasSent && ! empty($meta['delete_reason_code']) && $writesOff) {
            \App\Models\StockMovement::where('order_item_id', $line->id)->where('reason', 'sale')->update(['reason' => 'waste']);
        } elseif ($wasSent && $line->status === 'queued') {
            $stock->reverse($line, $staff->id);
        } elseif ($wasSent) {
            (new \App\Services\Shelf\ShelfLife)->returned($line);   // deleted without a write-off: the portions go back into their batch
        }

        // A cancelling ticket tells the kitchen to stop, unless the item was already served.
        $cancel = null;
        if ($wasSent && $line->status !== 'served') {
            $cancel = \App\Services\Kitchen\ProductionRouting::cancelTickets($order, collect([$line]), [
                'order_id' => $order->id, 'cancel' => true,
                'label' => $order->table?->label ? 'Table '.$order->table->label : ($order->tab_name ?: 'Quick receipt'),
            ], $staff->id)[0] ?? null;
        }

        $line->forceFill($meta + ['deleted_by_staff_id' => $staff->id, 'delete_authorized_by_staff_id' => $authBy?->id])->saveQuietly();
        OrderItem::where('parent_id', $line->id)->delete();
        $line->delete();
        $line->mix_group_id && $this->renormalizeMix($order->id, (int) $line->mix_group_id);

        AuditLogger::log(
            $wasSent ? AuditEvents::ITEM_DELETED_POST_PRINT : AuditEvents::ITEM_DELETED,
            $order->id, ['item' => $line->name, 'reason_code' => $meta['delete_reason_code'] ?? null, 'comment' => $meta['delete_comment'] ?? null,
                'write_off_type' => $meta['write_off_type'] ?? null, 'cost_bearer_staff_id' => $meta['cost_bearer_staff_id'] ?? null,
                'cancel_print_job_id' => $cancel?->id],
            $authBy?->id, null,
            ['entity_type' => 'order_item', 'entity_id' => $line->id, 'reason' => $reasonText, 'before' => $before]
        );

        return ['cancel_job' => $cancel];
    }

    public function assertGuestsEnabled(): void
    {
        if (! config('pos.show_guests', true)) {
            throw new ApiException('Guests are switched off for this store.', 'GUESTS_DISABLED', 422);
        }
    }

    /** Sets the number of guests. Raising adds guests; lowering removes empty highest-numbered ones. */
    public function setGuestCount(Order $order, Staff $staff, int $count, ?string $pin): void
    {
        $this->assertGuestsEnabled();
        if ($count < 1 || $count > 50) {
            throw new ApiException('Guests must be between 1 and 50.', 'BAD_REQUEST', 422);
        }
        $authBy = config('pos.guest_count_locked', true) ? (new Authorization)->require($staff, ['F_CGC'], $pin, 'change the number of guests') : null;

        $old = OrderGuest::where('order_id', $order->id)->count();
        while (OrderGuest::where('order_id', $order->id)->count() < $count) {
            $next = (int) OrderGuest::where('order_id', $order->id)->max('sequence_no') + 1;
            OrderGuest::create(['order_id' => $order->id, 'sequence_no' => $next]);
        }
        while (($have = OrderGuest::where('order_id', $order->id)->count()) > $count) {
            $last = (int) OrderGuest::where('order_id', $order->id)->max('sequence_no');
            if (OrderItem::where('order_id', $order->id)->where('guest_number', $last)->exists()) {
                throw new ApiException("Guest $last still has items. Move or delete them first, or delete the guest.", 'GUEST_HAS_ITEMS', 422);
            }
            OrderGuest::where('order_id', $order->id)->where('sequence_no', $last)->delete();
        }
        $order->update(['guest_count' => $count]);
        $this->notices[] = \App\Models\GuestBill::where('order_id', $order->id)->where('status', 'active')->exists()
            ? 'The guest count changed after a guest bill was printed: reprint the bill.' : null;
        $this->notices = array_values(array_filter($this->notices));

        AuditLogger::log(AuditEvents::GUEST_COUNT_CHANGED, $order->id, ['old' => $old, 'new' => $count], $authBy?->id, null, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'before' => ['guest_count' => $old], 'after' => ['guest_count' => $count],
        ]);
    }

    /**
     * Deletes a guest. "delete" discards their items (sent ones need the usual post-print authority and reason);
     * "transfer" moves them to the lowest-numbered guest. The count corrects itself.
     */
    public function deleteGuest(Order $order, Staff $staff, int $guest, string $mode, ?string $reason, array $opts = []): void
    {
        $this->assertGuestsEnabled();
        $numbers = OrderGuest::where('order_id', $order->id)->orderBy('sequence_no')->pluck('sequence_no')->map(fn ($n) => (int) $n)->all();
        if (! in_array($guest, $numbers, true)) {
            throw new ApiException("This order has no guest $guest.", 'BAD_GUEST', 422);
        }
        if (count($numbers) < 2) {
            throw new ApiException('An order needs at least one guest.', 'BAD_REQUEST', 422);
        }
        $target = $numbers[0] === $guest ? $numbers[1] : $numbers[0];
        $heads = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('guest_number', $guest)->get();

        if ($mode === 'transfer') {
            (new OrderMover)->toGuest($order, $heads, $target);
        } elseif ($mode === 'delete') {
            foreach ($heads as $h) {
                $this->deleteItem($order, $staff, $h->id, $reason, $opts);
            }
        } else {
            throw new ApiException('Choose delete or transfer.', 'BAD_REQUEST', 422);
        }

        OrderGuest::where('order_id', $order->id)->where('sequence_no', $guest)->delete();
        (new OrderMover)->syncGuestCount($order);
        AuditLogger::log(AuditEvents::GUEST_DELETED, $order->id, ['guest' => $guest, 'mode' => $mode, 'items' => $heads->count(), 'moved_to' => $mode === 'transfer' ? $target : null]);
    }

    /**
     * Weighed items flagged "adjust after cook" may have their net weight corrected once cooked
     * (the steak lost water on the grill). Only the weight changes; modifiers stay as they were sent.
     *
     * @param  array<string, mixed>  $raw  the whole request, so forbidden keys can be rejected
     */
    public function adjustWeight(Order $order, Staff $staff, int $lineId, float $netKg, ?string $reason, array $raw = []): void
    {
        $line = $this->line($order, $lineId);
        $item = $line->item_id ? Item::find($line->item_id) : null;

        if (! $item || ! $item->is_weighed || ! $item->adjust_weight_after_cook) {
            throw new ApiException('This item cannot be re-weighed after cooking.', 'WEIGHT_ADJUST_NOT_ALLOWED', 422);
        }
        if (! $line->isSent()) {
            throw new ApiException('This item has not been sent yet. Change its weight directly.', 'NOT_SENT', 409);
        }
        if (array_key_exists('modifiers', $raw) || array_key_exists('modifier_option_ids', $raw)) {
            throw new ApiException("Modifiers can't be changed when adjusting weight after cooking.", 'MODIFIERS_LOCKED', 422);
        }
        if (! $staff->hasPermission('F_DP')) {
            throw new ApiException("You don't have permission to change an item that was already sent to the kitchen (F_DP).", 'FORBIDDEN', 403);
        }
        if (! $reason || mb_strlen(trim($reason)) < 3) {
            throw new ApiException('A reason is required to adjust the weight after cooking.', 'REASON_REQUIRED', 422);
        }
        $netKg = round($netKg, 3);
        if ($netKg < 0.001 || $netKg > 999.999) {
            throw new ApiException('Enter the weight in kilograms.', 'BAD_WEIGHT', 422);
        }

        $old = (float) $line->qty;
        $line->update(['qty' => $netKg]);
        (new StockService)->weightChanged($line, $old, $netKg, $staff->id);

        AuditLogger::log(AuditEvents::WEIGHT_ADJUSTED_POST_COOK, $order->id, ['item' => $line->name], null, null, [
            'entity_type' => 'order_item', 'entity_id' => $line->id, 'reason' => $reason,
            'before' => ['qty' => $old], 'after' => ['qty' => $netKg],
        ]);
    }

    // ------------------------------------------------------------------ mixed drinks

    /** @param int[] $lineIds */
    public function linkMix(Order $order, array $lineIds): void
    {
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        if (count($lineIds) < 2 || count($lineIds) > 4) {
            throw new ApiException('A mix needs two to four drinks.', 'MIX_SIZE', 422);
        }
        $lines = collect($lineIds)->map(fn ($id) => $this->line($order, $id));
        if ($lines->contains(fn (OrderItem $l) => $l->isSent() || $l->is_comment || $l->mix_group_id || $l->entry_source)) {
            throw new ApiException('Only unsent drinks that are not already mixed can be linked.', 'MIX_NOT_ALLOWED', 422);
        }
        if ($lines->pluck('guest_number')->unique()->count() > 1) {
            throw new ApiException('All drinks in a mix must belong to the same guest.', 'MIX_NOT_ALLOWED', 422);
        }

        $group = (int) OrderItem::withTrashed()->max('mix_group_id') + 1;
        $n = $lines->count();
        $each = round(1 / $n, 5);
        foreach ($lines->values() as $i => $l) {
            $l->update(['mix_group_id' => $group, 'mix_ratio' => $i === $n - 1 ? round(1 - $each * ($n - 1), 5) : $each]);
        }
    }

    /** @param array<int|string, float|int|string> $ratios line id => share of the drink (fractions of 1) */
    public function setMixRatios(Order $order, int $group, array $ratios): void
    {
        $members = OrderItem::where('order_id', $order->id)->where('mix_group_id', $group)->get()->keyBy('id');
        if ($members->isEmpty()) {
            throw new ApiException('That mix is not on this order.', 'NOT_FOUND', 404);
        }
        if ($members->contains(fn (OrderItem $l) => $l->isSent())) {
            throw new ApiException('This mix was already sent to the bar.', 'ITEM_LOCKED', 409);
        }
        if (count($ratios) !== $members->count() || array_diff(array_map('intval', array_keys($ratios)), $members->keys()->all())) {
            throw new ApiException('Give a ratio for every drink in the mix.', 'MIX_RATIOS_INVALID', 422);
        }
        $sum = 0.0;
        foreach ($ratios as $r) {
            if (! is_numeric($r) || (float) $r <= 0 || (float) $r >= 1) {
                throw new ApiException('Each ratio must be more than 0 and less than 1.', 'MIX_RATIOS_INVALID', 422);
            }
            $sum += (float) $r;
        }
        if (abs($sum - 1.0) > 0.001) {
            throw new ApiException('The ratios must add up to 1 (100%).', 'MIX_RATIOS_INVALID', 422);
        }
        foreach ($ratios as $id => $r) {
            $members[(int) $id]->update(['mix_ratio' => round((float) $r, 5)]);
        }
    }

    public function unlinkMix(Order $order, int $group): void
    {
        $members = OrderItem::where('order_id', $order->id)->where('mix_group_id', $group)->get();
        if ($members->isEmpty()) {
            throw new ApiException('That mix is not on this order.', 'NOT_FOUND', 404);
        }
        if ($members->contains(fn (OrderItem $l) => $l->isSent())) {
            throw new ApiException('This mix was already sent to the bar.', 'ITEM_LOCKED', 409);
        }
        OrderItem::whereIn('id', $members->pluck('id'))->update(['mix_group_id' => null, 'mix_ratio' => null]);
    }

    private function renormalizeMix(int $orderId, int $group): void
    {
        $left = OrderItem::where('order_id', $orderId)->where('mix_group_id', $group)->get();
        if ($left->count() < 2) {
            OrderItem::whereIn('id', $left->pluck('id'))->update(['mix_group_id' => null, 'mix_ratio' => null]);

            return;
        }
        $total = (float) $left->sum('mix_ratio') ?: 1.0;
        $n = $left->count();
        $acc = 0.0;
        foreach ($left->values() as $i => $l) {
            $r = $i === $n - 1 ? round(1 - $acc, 5) : round((float) $l->mix_ratio / $total, 5);
            $acc += $r;
            $l->update(['mix_ratio' => $r]);
        }
    }

    public function addGuest(Order $order): int
    {
        $this->assertGuestsEnabled();
        $next = (int) OrderGuest::where('order_id', $order->id)->max('sequence_no') + 1;
        OrderGuest::create(['order_id' => $order->id, 'sequence_no' => $next]);
        $order->update(['guest_count' => OrderGuest::where('order_id', $order->id)->count()]);

        return $next;
    }

    /**
     * Sends unsent lines to the kitchen and queues a print job. On orders that use courses only
     * lines up to the fired course go (VIP and course 1 at first); later courses wait for fireNextCourse.
     */
    public function fire(Order $order, Staff $staff): PrintJob
    {
        $all = OrderItem::where('order_id', $order->id)->where('status', OrderItem::NEW)->orderBy('guest_number')->orderBy('id')->get();
        $useCourses = ItemEntry::coursesEnabled($order);
        $heads = $all->where('is_modifier', false)
            ->reject(fn (OrderItem $l) => $l->is_comment && $l->parent_id)   // a note travels with its item
            ->filter(fn (OrderItem $l) => ! $useCourses || $l->course_no <= $order->firedFor((int) $l->guest_number));

        if ($heads->isEmpty()) {
            $waiting = $all->where('is_modifier', false)->isNotEmpty();
            throw new ApiException(
                $waiting ? 'Nothing to send in the current course. Use Fire next course to release the next one.' : 'Nothing new to send to the kitchen.',
                'NOTHING_TO_SEND', 422
            );
        }

        $mods = $all->where('is_modifier', true)->groupBy('parent_id');
        $notes = $all->where('is_comment', true)->whereNotNull('parent_id')->groupBy('parent_id');
        // option id => cooking type ('' when none) for options whose group is NOT cooked together with the main item
        // (an option with a production place of its own is made apart whatever its group says)
        $apartRows = DB::table('modifier_options')->join('modifier_groups', 'modifier_groups.id', '=', 'modifier_options.modifier_group_id')->leftJoin('production_places as op', 'op.id', '=', 'modifier_options.production_place_id')
            ->where(fn ($q) => $q->where('modifier_groups.cook_together', false)->orWhereNotNull('modifier_options.production_place_id'))
            ->whereIn('modifier_options.id', $all->where('is_modifier', true)->pluck('option_id')->filter()->unique())
            ->selectRaw("modifier_options.id as oid, coalesce(op.name, modifier_groups.cooking_type, '') as ct, coalesce(modifier_options.production_place_id, modifier_groups.production_place_id) as pid")->get();
        $apart = $apartRows->pluck('ct', 'oid')->all();
        $apartPlace = $apartRows->pluck('pid', 'oid')->all();   // option id => production place the option is made at (null: no place of its own)
        $payload = [
            'order_id' => $order->id,
            'label' => $order->table?->label ? 'Table '.$order->table->label : ($order->tab_name ?: 'Quick receipt'),
            'waiter' => $order->waiter?->name,
            'top_priority' => $order->top_priority,
        ];
        $rowsOf = function (OrderItem $l) use ($mods, $apart, $apartPlace, $useCourses, $notes) {
                $mine = ($mods->get($l->id) ?? collect());
                $alone = $mine->filter(fn (OrderItem $m) => $m->option_id && isset($apart[$m->option_id]));   // modifiers prepared separately from the main item
                $row = [
                'qty' => (float) $l->qty, 'name' => $l->name, 'size' => $l->size_name, 'guest' => $l->guest_number,
                'course' => $l->course, 'course_no' => $l->course_no,
                'course_name' => $useCourses ? ItemEntry::courseName($l->course_no) : null,
                'is_comment' => $l->is_comment,
                'notes' => ($notes->get($l->id) ?? collect())->pluck('name')->values()->all(),
                'weight' => $l->entry_source ? ['net_kg' => (float) $l->qty, 'gross_kg' => $l->gross_qty, 'source' => $l->entry_source] : null,
                'mix' => $l->mix_group_id ? ['group' => $l->mix_group_id, 'ratio' => $l->mix_ratio] : null,
                'modifiers' => $mine->reject(fn (OrderItem $m) => $alone->contains('id', $m->id))->map(fn (OrderItem $m) => $m->ingredient_id && ! $m->option_id
                    ? $m->qty.' × '.$m->name : ItemEntry::label($m))->values()->all(),
                ];

                // "Cook together with main item" off: the option is its own line (at its cooking type) so the other station prepares it separately.
                $extra = $alone->map(fn (OrderItem $m) => ['qty' => (float) $l->qty, 'name' => ItemEntry::label($m), 'size' => null, 'guest' => $l->guest_number, 'course' => $l->course, 'course_no' => $l->course_no,
                    'course_name' => $row['course_name'], 'is_comment' => false, 'notes' => [], 'weight' => null, 'mix' => null, 'modifiers' => [],
                    'separate_for' => $l->name, 'cooking_type' => $apart[$m->option_id] ?: null, 'place_id' => ($apartPlace[$m->option_id] ?? null) ? (int) $apartPlace[$m->option_id] : null, 'parent_id' => $m->id]);

                return collect([$row])->concat($extra);
        };

        $ids = $heads->pluck('id');
        OrderItem::where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('parent_id', $ids))->update(['status' => 'queued', 'sent_at' => now()]);
        (new StockService)->writeOff($heads->each->refresh(), $staff->id);

        // One ticket per production place (Kitchen, Bar, Barista, Bakery…): each prints on that place's printer and shows on that place's
        // kitchen-display station. Items with no place go on one ticket for the default kitchen printer.
        // The jobs stay 'pending' until the printer has really taken them (PrintService); a failure retries and never blocks the order.
        $names = \App\Services\Kitchen\ProductionRouting::names();
        $jobs = [];
        // Each line goes on the ticket of its production place. An option made at a place of its own goes on that place's ticket, whatever the item's place is.
        $buckets = [];
        $mains = [];
        $apartIds = [];
        foreach (\App\Services\Kitchen\ProductionRouting::group($heads) as $placeId => $group) {
            foreach ($group as $l) {
                $mains[$placeId][] = $l->id;
                foreach ($rowsOf($l) as $row) {
                    $to = (int) ($row['place_id'] ?? 0) ?: $placeId;
                    if (isset($row['parent_id'])) {
                        $apartIds[$to][] = $row['parent_id'];
                    }
                    unset($row['place_id'], $row['parent_id']);
                    $buckets[$to][] = $row;
                }
            }
        }
        $jobOf = [];
        foreach ($buckets as $placeId => $lines) {
            $job = PrintJob::create([
                'order_id' => $order->id, 'kind' => 'kitchen', 'status' => 'pending', 'created_by_staff_id' => $staff->id,
                'payload' => $payload + ['place_id' => $placeId ?: null, 'place' => $placeId ? ($names[$placeId]['name'] ?? null) : null, 'lines' => $lines],
            ]);
            app(\App\Services\Devices\PrintService::class)->attemptAfterCommit($job->id);
            // The same job is the kitchen display's ticket: its lines are the ones just sent.
            $mine = $mains[$placeId] ?? [];
            $mine && OrderItem::where(fn ($q) => $q->whereIn('id', $mine)->orWhereIn('parent_id', $mine))->update(['ticket_id' => $job->id]);
            $jobs[] = $job;
            $jobOf[$placeId] = $job->id;
        }
        foreach ($apartIds as $placeId => $ids) {   // after every item's own update, so an option made at another place keeps the ticket of the place that makes it
            OrderItem::whereIn('id', $ids)->update(['ticket_id' => $jobOf[$placeId]]);
        }
        $job = $jobs[0];

        AuditLogger::log(AuditEvents::KITCHEN_FIRED, $order->id, [
            'print_job_id' => $job->id, 'print_job_ids' => array_map(fn ($j) => $j->id, $jobs), 'lines' => $heads->count(),
        ]);

        return $job;
    }

    /** Releases the next waiting course to the kitchen: for one guest alone ($guest), or for the whole table. */
    public function fireNextCourse(Order $order, Staff $staff, ?int $guest = null): PrintJob
    {
        $this->assertCourses($order);
        $next = OrderItem::where('order_id', $order->id)->where('status', OrderItem::NEW)->where('is_modifier', false)->where('is_comment', false)
            ->when($guest !== null, fn ($q) => $q->where('guest_number', $guest))
            ->get(['guest_number', 'course_no'])
            ->filter(fn ($l) => $l->course_no > ($guest !== null ? $order->firedFor($guest) : (int) $order->fired_course))->min('course_no');
        if ($next === null) {
            throw new ApiException('No later course is waiting.', 'NOTHING_TO_SEND', 422);
        }

        return $this->fireCourse($order, $staff, (int) $next, $guest);
    }

    /**
     * Fires the chosen course: it, and any earlier course still waiting, go to the kitchen (courses are released in order,
     * so a "fired course" only moves forward). With a guest, only that guest's items move: one guest can start with a drink while
     * another waits for dessert, each fired on their own. Without one it is the whole table. The waiter and the kitchen screen both use this.
     */
    public function fireCourse(Order $order, Staff $staff, int $course, ?int $guest = null): PrintJob
    {
        $this->assertCourses($order);
        $already = $guest !== null ? $order->firedFor($guest) : (int) $order->fired_course;
        $waiting = OrderItem::where('order_id', $order->id)->where('status', OrderItem::NEW)->where('is_modifier', false)->where('is_comment', false)
            ->when($guest !== null, fn ($q) => $q->where('guest_number', $guest))
            ->where('course_no', '<=', $course)->where('course_no', '>', $already)->exists();
        if ($course <= $already || ! $waiting) {
            throw new ApiException('Nothing is waiting in that course.', 'NOTHING_TO_SEND', 422);
        }

        $before = ['fired_course' => (int) $order->fired_course, 'fired_courses' => $order->fired_courses];
        if ($guest !== null) {
            $map = (array) ($order->fired_courses ?? []);
            $map[(string) $guest] = $course;
            $order->update(['fired_courses' => $map]);
        } else {
            $order->update(['fired_course' => $course, 'fired_courses' => array_filter((array) $order->fired_courses, fn ($v) => (int) $v > $course) ?: null]);   // the whole table is now at least this far
        }
        $job = $this->fire($order->refresh()->loadMissing(['table:id,label', 'waiter:id,name']), $staff);
        AuditLogger::log(AuditEvents::COURSE_FIRED, $order->id, ['course' => $course, 'guest' => $guest], null, $staff->id, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'before' => $before, 'after' => ['fired_course' => (int) $order->fired_course, 'fired_courses' => $order->fired_courses],
        ]);

        return $job;
    }

    private function assertCourses(Order $order): void
    {
        if (! ItemEntry::coursesEnabled($order)) {
            throw new ApiException('Courses are not used on this kind of order.', 'COURSES_NOT_AVAILABLE', 422);
        }
    }

    public function setPriority(Order $order, bool $on): void
    {
        $before = $order->top_priority;
        $order->update(['top_priority' => $on]);
        AuditLogger::log(AuditEvents::ORDER_PRIORITY_CHANGED, $order->id, [], null, null, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'before' => ['top_priority' => $before], 'after' => ['top_priority' => $on],
        ]);
    }

    /** The original two-percentage entry (F_ID, checked on the route); now stored as ordinary discount rows. */
    public function setAdjustments(Order $order, float $discountPct, float $surchargePct, ?Staff $staff = null): void
    {
        app(AdjustmentService::class)->setLegacy($order, $staff ?? auth()->user(), $discountPct, $surchargePct);
    }

    public function hold(Order $order): void
    {
        if ($order->order_type === 'table') {
            throw new ApiException('Table orders stay on the floor plan; only tabs, take-out and quick receipts can be put on hold.', 'HOLD_NOT_ALLOWED', 422);
        }
        $order->update(['status' => 'held', 'held_at' => now()]);
        AuditLogger::log(AuditEvents::ORDER_HELD, $order->id);
    }

    public function resume(Order $order): void
    {
        if ($order->status !== 'held') {
            throw new ApiException('This order is not on hold.', 'ORDER_NOT_HELD', 409);
        }
        $order->update(['status' => 'open', 'held_at' => null]);
        AuditLogger::log(AuditEvents::ORDER_RESUMED, $order->id);
    }

    /**
     * Until payments exist (Phase 8) an order with items can only be closed by
     * someone holding ORDER_CLOSE_UNPAID, with a reason that lands in the audit log.
     */
    public function close(Order $order, Staff $staff, ?string $reason, TotalsService $totals): void
    {
        $isOwner = (int) $order->waiter_id === (int) $staff->id;
        if (! $isOwner && ! $staff->isManager()) {
            throw new ApiException("You can't close another server's order.", 'FORBIDDEN', 403);
        }

        $t = $totals->forOrder($order->load('items'));
        $hasItems = $order->items->where('is_modifier', false)->where('is_comment', false)->isNotEmpty();

        if (\App\Models\Payment::hasPending($order->id)) {
            throw new ApiException('A payment is waiting for the guest. Finish or cancel it first.', 'PAYMENT_PENDING', 409);
        }
        $settled = \App\Models\Payment::paidCents($order->id) >= TotalsService::cents($t['total']);

        if ($hasItems && ! $settled) {
            if (! $staff->hasPermission('ORDER_CLOSE_UNPAID')) {
                throw new ApiException(
                    'This order has items and is not fully paid. Take payment, or ask a manager to close it unpaid.',
                    'PAYMENT_REQUIRED', 403
                );
            }
            if (! $reason || mb_strlen(trim($reason)) < 3) {
                throw new ApiException('A reason is required to close an order without payment.', 'REASON_REQUIRED', 422);
            }
        }

        $previous = $order->status;
        $order->update([
            'status' => 'closed', 'closed_at' => now(), 'active_table_id' => null,
            'close_reason' => $reason ? mb_substr(trim($reason), 0, 255) : null, 'closed_by_staff_id' => $staff->id,
        ]);
        OrderTables::release($order);
        app(\App\Services\Service\ReservationService::class)->orderClosed($order);

        AuditLogger::log(
            $hasItems && ! $settled ? AuditEvents::ORDER_CLOSED_UNPAID : AuditEvents::ORDER_CLOSED,
            $order->id,
            ['previous_status' => $previous, 'closed_by_manager_override' => ! $isOwner, 'total' => $t['total']],
            ! $isOwner ? $staff->id : null,
            null,
            ['entity_type' => 'order', 'entity_id' => $order->id, 'reason' => $reason, 'before' => ['status' => $previous], 'after' => ['status' => 'closed', 'total' => $t['total']]]
        );
    }

    /**
     * Cancels a whole order. Needs ORDER_VOID (or a PIN from someone holding it) and a reason. An order that has been paid
     * cannot be voided: refund it first. Kitchen tickets are taken off the board, queued stock goes back and the kitchen is
     * told to stop what has not been cooked. The order stays on file as "voided" with who did it and why.
     */
    public function voidOrder(Order $order, Staff $staff, ?string $reason, ?string $pin, array $perms = ['ORDER_VOID']): void
    {
        if (! $order->isLive()) {
            throw new ApiException('This order is already closed.', 'ORDER_NOT_EDITABLE', 409);
        }
        $authBy = (new Authorization)->require($staff, $perms, $pin, 'void an order');
        if (! $reason || mb_strlen(trim($reason)) < 3) {
            throw new ApiException('A reason is required to void an order.', 'REASON_REQUIRED', 422);
        }
        if (\App\Models\Payment::hasPending($order->id)) {
            throw new ApiException('A payment is waiting for the guest. Finish or cancel it first.', 'PAYMENT_PENDING', 409);
        }
        $net = \App\Models\Payment::paidCents($order->id)
            - (int) \App\Models\Payment::where('order_id', $order->id)->where('status', \App\Models\Payment::SUCCEEDED)->pluck('id')->sum(fn ($id) => \App\Models\Refund::refundedCents($id));
        if ($net > 0) {
            throw new ApiException('This order has been paid. Refund the payment first, then void it.', 'ORDER_PAID', 409);
        }

        $order->load('items');
        $totals = app(TotalsService::class)->forOrder($order);
        $sent = $order->items->where('is_modifier', false)->where('is_comment', false)->where('status', '!=', OrderItem::NEW);
        $toStop = $sent->whereIn('status', ['queued', 'cooking']);

        $stock = new StockService;
        foreach ($toStop->where('status', 'queued') as $line) {
            $stock->reverse($line, $staff->id);
        }
        if ($toStop->isNotEmpty()) {
            \App\Services\Kitchen\ProductionRouting::cancelTickets($order, $toStop->values(), [
                'order_id' => $order->id, 'cancel' => true, 'voided' => true,
                'label' => $order->table?->label ? 'Table '.$order->table->label : ($order->tab_name ?: 'Order '.$order->id),
            ], $staff->id);
        }
        PrintJob::where('order_id', $order->id)->where('kind', 'kitchen')->whereNull('bumped_at')->update(['bumped_at' => now(), 'bumped_by_staff_id' => $staff->id]);
        \App\Models\GuestBill::where('order_id', $order->id)->where('status', 'active')->update([
            'status' => 'voided', 'voided_at' => now(), 'voided_by_staff_id' => $staff->id, 'void_authorized_by_staff_id' => $authBy?->id, 'void_reason' => 'Order voided',
        ]);

        $previous = $order->status;
        $order->update([
            'status' => 'voided', 'closed_at' => now(), 'active_table_id' => null,
            'close_reason' => mb_substr(trim($reason), 0, 255), 'closed_by_staff_id' => $staff->id,
        ]);
        OrderTables::release($order);

        AuditLogger::log(AuditEvents::ORDER_VOIDED, $order->id, ['previous_status' => $previous, 'total' => $totals['total'], 'sent_items' => $sent->count(), 'owner_id' => $order->waiter_id], $authBy?->id, $staff->id, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'reason' => $reason, 'before' => ['status' => $previous], 'after' => ['status' => 'voided', 'total' => $totals['total']],
        ]);
    }

    // ------------------------------------------------------------------ helpers

    private function loadItem(int $id): Item
    {
        $item = Item::with(['sizeScale.sizes', 'modifierGroups.options', 'outOfStock', 'prices', 'recipe'])->where('is_active', true)->find($id);

        return $item ?? throw new ApiException('That item is not on the menu.', 'ITEM_NOT_FOUND', 422);
    }

    /** The other half of a split item: same build-your-own kind, same sizes, both splittable. */
    private function secondHalf(Item $first, int $id): Item
    {
        $second = $this->loadItem($id);
        if (! $first->is_splittable || ! $second->is_splittable || ! $first->scheme_code
            || $second->scheme_code !== $first->scheme_code || $second->size_scale_id !== $first->size_scale_id) {
            throw new ApiException('Those two items cannot be sold as halves of one.', 'SPLIT_NOT_ALLOWED', 422);
        }

        return $second;
    }

    private function lineName(Item $item, ?Item $second): string
    {
        return $second ? "½ {$item->name} + ½ {$second->name}" : $item->name;
    }

    /** @return array{0: float, 1: array|null} quantity and, for weighed items, the weighing */
    private function quantityFor(ItemEntry $entry, Item $item, array $in, Staff $staff): array
    {
        if ($item->is_weighed) {
            if (empty($in['weight'])) {
                throw new ApiException('Weigh this item first.', 'WEIGHT_REQUIRED', 422);
            }
            $w = $entry->weigh($in['weight'], $staff, $item);

            return [$w['net'], $w];
        }
        if (! empty($in['weight'])) {
            throw new ApiException('This item is not sold by weight.', 'NOT_WEIGHED', 422);
        }

        return [$this->qty($in['qty'] ?? 1, $staff), null];
    }

    /** Fractions follow the store setting: not in use, in use (needs F_EFA), or weighed items only. */
    private function qty(mixed $raw, Staff $staff): float
    {
        $qty = round((float) $raw, 3);
        if ($qty < 0.001 || $qty > 999.999) {
            throw new ApiException('Quantity must be between 0.001 and 999.999.', 'BAD_QUANTITY', 422);
        }
        if (floor($qty) !== $qty) {
            $policy = (string) config('pos.fractional_quantity', 'in_use');
            if ($policy === 'not_in_use') {
                throw new ApiException('Fractional quantities are switched off for this store.', 'FRACTIONS_DISABLED', 422);
            }
            if ($policy === 'weighed_only') {
                throw new ApiException('Only weighed items can have a fractional quantity.', 'FRACTIONS_DISABLED', 422);
            }
            if (! $staff->hasPermission('F_EFA')) {
                throw new ApiException("You don't have permission to use fractional quantities (F_EFA).", 'FORBIDDEN', 403);
            }
        }

        return $qty;
    }

    /**
     * A counted item ("2 left") can be ordered until that count is used up. What is already on unsent lines (this order and others) is spoken for,
     * because the balance only runs down when a line is sent; $ignoreLine is the line being changed, which must not count against itself.
     */
    private function assertInStock(Item $item, float $qty, ?int $ignoreLine = null): void
    {
        $oos = $item->outOfStock;
        if (! $oos) {
            return;
        }
        if ($oos->balance === null || (float) $oos->balance <= 0) {
            throw new ApiException("{$item->name} is out of stock.", 'ITEM_OUT_OF_STOCK', 422);
        }
        $spoken = (float) OrderItem::where('item_id', $item->id)->whereNull('sent_at')->where('is_modifier', false)->where('is_comment', false)
            ->when($ignoreLine, fn ($q) => $q->where('id', '!=', $ignoreLine))
            ->whereIn('order_id', Order::whereIn('status', Order::LIVE)->select('id'))->sum('qty');
        $left = max(0.0, (float) $oos->balance - $spoken);
        if ($left + 1e-9 < $qty) {
            $n = rtrim(rtrim(number_format($left, 2, '.', ''), '0'), '.');

            throw new ApiException($left <= 0 ? "{$item->name} is out of stock: all that is left is already on orders." : "Only {$n} {$item->name} left.", 'ITEM_OUT_OF_STOCK', 422);
        }
    }

    /**
     * Base price at a size; a split item is the average of its two halves.
     *
     * @return array{0: float, 1: int, 2: ?string, 3: ?int} unit price, price list id, size name, size id
     */
    private function price(Item $item, ?int $sizeId, ?Item $second = null, ?Order $order = null): array
    {
        $sizeName = null;
        if ($item->sizeScale) {
            $size = $sizeId ? $item->sizeScale->sizes->firstWhere('id', $sizeId) : $item->sizeScale->sizes->firstWhere('is_default', true);
            if (! $size) {
                throw new ApiException('Unknown size for this item.', 'BAD_SIZE', 422);
            }
            $sizeName = $size->name;
            $sizeId = $size->id;
        } elseif ($sizeId) {
            throw new ApiException('This item has no sizes.', 'BAD_SIZE', 422);
        }

        $resolver = app(PricingService::class);   // honours the order's price category and off-schedule list
        $order = $second ? null : $order;         // a half-and-half item is always priced by the schedule
        $p = $resolver->resolve($order, $item, $sizeId);
        if (! $p) {
            throw new ApiException("{$item->name} has no price right now.", 'ITEM_NOT_PRICED', 422);
        }
        $price = (float) $p['price'];
        if ($second) {
            $p2 = $resolver->resolve($order, $second, $sizeId);
            if (! $p2) {
                throw new ApiException("{$second->name} has no price right now.", 'ITEM_NOT_PRICED', 422);
            }
            $price = intdiv(TotalsService::cents($price) + TotalsService::cents($p2['price']) + 1, 2) / 100;
        }

        return [$price, $p['price_list_id'], $sizeName, $sizeId];
    }

    /**
     * When the order forces a price list, the schedule price the line would otherwise have is kept so that
     * removing the category or going back on schedule restores it.
     *
     * @return array{original_unit_price: ?string, original_price_list_id: ?int}
     */
    private function scheduleOriginal(Order $order, Item $item, ?int $sizeId, ?Item $second, float $unit): array
    {
        $none = ['original_unit_price' => null, 'original_price_list_id' => null];
        if ($second || ! app(PricingService::class)->forcedListId($order)) {
            return $none;
        }
        $base = app(PriceResolver::class)->resolve($item, $sizeId);

        return $base && abs((float) $base['price'] - $unit) > 0.0001
            ? ['original_unit_price' => $base['price'], 'original_price_list_id' => $base['price_list_id']] : $none;
    }

    private function guest(Order $order, ?int $guest): int
    {
        $numbers = OrderGuest::where('order_id', $order->id)->orderBy('sequence_no')->pluck('sequence_no')->all();
        $guest ??= $numbers[0] ?? 1;
        if (! in_array($guest, $numbers, true)) {
            throw new ApiException("This order has no guest $guest.", 'BAD_GUEST', 422);
        }

        return $guest;
    }

    private function line(Order $order, int $lineId): OrderItem
    {
        return OrderItem::where('order_id', $order->id)->where('is_modifier', false)->find($lineId)
            ?? throw new ApiException('That item is not on this order.', 'NOT_FOUND', 404);
    }
}
