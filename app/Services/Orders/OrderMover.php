<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Discount;
use App\Models\Order;
use App\Models\OrderGuest;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one re-parenting primitive. Moving to another guest, splitting a serving,
 * dividing an order, transferring items to another order and merging orders all end up
 * changing order_id / guest_number on a line and its modifier rows. Permission checks live
 * in the callers (Authorization); this class only enforces what is structurally impossible.
 */
class OrderMover
{
    // ------------------------------------------------------------------ selection

    /**
     * The chosen lines plus every other member of any mixed drink they belong to (a mix moves as one).
     *
     * @param  int[]  $lineIds
     * @return Collection<int, OrderItem>
     */
    public function heads(Order $order, array $lineIds): Collection
    {
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        $heads = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->whereIn('id', $lineIds)->get();
        if (! $lineIds || $heads->count() !== count($lineIds)) {
            throw new ApiException('One of those items is not on this order.', 'NOT_FOUND', 404);
        }
        $groups = $heads->pluck('mix_group_id')->filter()->unique();
        if ($groups->isNotEmpty()) {
            $heads = $heads->merge(OrderItem::where('order_id', $order->id)->where('is_modifier', false)->whereIn('mix_group_id', $groups)->get())->unique('id');
        }

        return $heads->values();
    }

    /** @return Collection<int, OrderItem> every head line of the given guests */
    public function headsOfGuests(Order $order, array $guests): Collection
    {
        return OrderItem::where('order_id', $order->id)->where('is_modifier', false)->whereIn('guest_number', $guests)->get();
    }

    // ------------------------------------------------------------------ within one order

    /** @param Collection<int, OrderItem> $heads */
    public function toGuest(Order $order, Collection $heads, int $guest): void
    {
        $this->assertGuest($order, $guest);
        $ids = $heads->pluck('id');
        OrderItem::where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('parent_id', $ids))->update(['guest_number' => $guest]);
    }

    public function assertGuest(Order $order, int $guest): void
    {
        if (! OrderGuest::where('order_id', $order->id)->where('sequence_no', $guest)->exists()) {
            throw new ApiException("This order has no guest $guest.", 'BAD_GUEST', 422);
        }
    }

    /**
     * Moves part of a line to another guest by splitting it. Moving the whole quantity is a plain move.
     * Half-and-half, weighed and mixed lines can only move whole.
     *
     * @return OrderItem the line now under $guest
     */
    public function portionToGuest(Order $order, OrderItem $line, float $qty, int $guest): OrderItem
    {
        $this->assertGuest($order, $guest);
        $have = (int) round($line->qty * 1000);
        $want = (int) round($qty * 1000);
        if ($want < 1 || $want > $have) {
            throw new ApiException("Only {$line->qty} of {$line->name} is on the order.", 'BAD_QUANTITY', 422);
        }
        if ($want === $have) {
            $this->toGuest($order, collect([$line]), $guest);

            return $line->refresh();
        }
        $this->assertPortionable($line);

        $fragment = $this->fragment($line, $want / 1000, $guest);
        $keep = ($have - $want) / 1000;
        $this->splitStock($line, [$line->id => $keep, $fragment->id => $want / 1000], $have / 1000);
        $line->update(['qty' => $keep]);

        return $fragment;
    }

    public function assertPortionable(OrderItem $line): void
    {
        if ($line->is_comment || $line->entry_source !== null || $line->is_split || $line->mix_group_id) {
            throw new ApiException(
                $line->is_split ? "A half-and-half item can't be divided among guests." : 'This item can only be moved whole.',
                'SPLIT_NOT_ALLOWED', 422
            );
        }
    }

    /** A copy of a line (and its modifier rows) with a different quantity, under $guest. */
    public function fragment(OrderItem $line, float $qty, int $guest): OrderItem
    {
        $new = $line->replicate(['client_key']);
        $new->qty = $qty;
        $new->guest_number = $guest;
        $new->save();
        // A percentage on the line applies to its share as well. A cash amount stays with the original portion
        // (it cannot be divided without inventing a rule), so splitting never adds discount.
        foreach (Discount::where('order_item_id', $line->id)->get() as $d) {
            if ($d->math() === 'percent') {
                $copy = $d->replicate();
                $copy->order_item_id = $new->id;
                $copy->save();
            }
        }
        foreach (OrderItem::where('parent_id', $line->id)->get() as $child) {
            $copy = $child->replicate(['client_key']);
            $copy->parent_id = $new->id;
            $copy->guest_number = $guest;
            $copy->save();
        }

        return $new;
    }

    /**
     * Keeps the stock ledger true when a sent line is divided: its movements are shared out in proportion.
     *
     * @param  array<int, float>  $newQty  line id => quantity after the split (the original must be among them)
     */
    public function splitStock(OrderItem $orig, array $newQty, float $oldQty): void
    {
        if (! $orig->isSent() || $oldQty <= 0) {
            return;
        }
        $moves = \App\Models\StockMovement::where('order_item_id', $orig->id)->get();
        foreach ($moves as $m) {
            $rest = (float) $m->qty;
            foreach ($newQty as $lineId => $q) {
                if ($lineId === $orig->id) {
                    continue;
                }
                $share = round((float) $m->qty * $q / $oldQty, 4);
                \App\Models\StockMovement::create([
                    'ingredient_id' => $m->ingredient_id, 'order_id' => $m->order_id, 'order_item_id' => $lineId,
                    'qty' => $share, 'reason' => $m->reason, 'created_by_staff_id' => $m->created_by_staff_id,
                ]);
                $rest -= $share;
            }
            $m->update(['qty' => round($rest, 4)]);
        }
    }

    // ------------------------------------------------------------------ between orders

    /**
     * Moves lines (with modifiers and mix partners) into $dest. Each source guest gets a fresh guest in
     * the destination, labelled with where it came from.
     *
     * @param  Collection<int, OrderItem>  $heads
     * @return array<int, int> source guest => destination guest
     */
    public function toOrder(Order $src, Order $dest, Collection $heads): array
    {
        $map = [];
        foreach ($heads->pluck('guest_number')->unique()->sort()->values() as $g) {
            $map[(int) $g] = $this->guestFor($dest, $src, (int) $g);
        }
        foreach ($heads as $h) {
            $ids = [$h->id];
            OrderItem::where(fn ($q) => $q->where('id', $h->id)->orWhere('parent_id', $h->id))
                ->update(['order_id' => $dest->id, 'guest_number' => $map[(int) $h->guest_number], 'client_key' => null]);
            DB::table('stock_movements')->whereIn('order_item_id', $ids)->update(['order_id' => $dest->id]);
        }
        // Line-level discounts travel with their line; the destination's own lists decide the price from here on.
        Discount::whereIn('order_item_id', $heads->pluck('id'))->update(['order_id' => $dest->id]);
        app(PricingService::class)->repriceOrder($dest);
        $this->syncGuestCount($src);
        $this->syncGuestCount($dest);

        return $map;
    }

    /** Adds a guest to $dest standing in for a guest of $src. */
    public function guestFor(Order $dest, Order $src, int $srcGuest): int
    {
        $next = (int) OrderGuest::where('order_id', $dest->id)->max('sequence_no') + 1;
        $own = OrderGuest::where('order_id', $src->id)->where('sequence_no', $srcGuest)->value('display_name');
        $where = $src->table?->label ? 'at table '.$src->table->label : ($src->tab_name ? 'tab '.$src->tab_name : null);
        $label = ($own ?: "Guest $srcGuest").' (from order '.$src->id.($where ? ' '.$where : '').')';
        OrderGuest::create(['order_id' => $dest->id, 'sequence_no' => $next, 'display_name' => mb_substr($label, 0, 80), 'moved_from_order_id' => $src->id]);

        return $next;
    }

    public function syncGuestCount(Order $order): void
    {
        $order->update(['guest_count' => max(1, OrderGuest::where('order_id', $order->id)->count())]);
    }

    /** Drops the listed guests when they have no items left (an order always keeps at least one guest). */
    public function dropEmptyGuests(Order $order, array $guests): void
    {
        foreach ($guests as $g) {
            $left = OrderGuest::where('order_id', $order->id)->count();
            $has = OrderItem::where('order_id', $order->id)->where('guest_number', $g)->exists();
            if ($left > 1 && ! $has) {
                OrderGuest::where('order_id', $order->id)->where('sequence_no', $g)->delete();
            }
        }
        $this->syncGuestCount($order);
    }

    /** Discount and surcharge rows and percentages never survive a combine: the operator re-applies what still applies. */
    public function clearAdjustments(Order $order): void
    {
        app(AdjustmentService::class)->clearAll($order);
        $order->update(['discount_pct' => 0, 'surcharge_pct' => 0]);
    }

    public function fixedDiscountWarning(Order $order): ?string
    {
        $fixed = Discount::where('order_id', $order->id)->where('type', 'fixed_amount')->exists();

        return $fixed ? 'This order has a fixed-amount discount. It does not divide: each part gets the full amount again.' : null;
    }
}
