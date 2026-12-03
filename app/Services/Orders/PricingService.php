<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Catalog\Item;
use App\Models\Catalog\PriceList;
use App\Models\Discount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceCategory;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Catalog\PriceResolver;
use App\Support\AuditEvents;

/**
 * Which price list prices a line (Order Guide §20 price categories, §21 off-schedule selling).
 * Precedence: a line's own price list > the order's price category > the order's off-schedule list > the schedule.
 * The price a line had before any of these is kept in original_unit_price so removing the override restores it.
 */
class PricingService
{
    public function __construct(private readonly PriceResolver $resolver) {}

    /** @return array{price: string, price_list_id: int, price_list: string}|null */
    public function resolve(?Order $order, Item $item, ?int $sizeId): ?array
    {
        if ($order && ($listId = $this->forcedListId($order, true))) {
            if ($p = $this->resolver->resolveOnList($item, $sizeId, $listId)) {
                return $p;
            }
        }

        return $this->resolver->resolve($item, $sizeId);
    }

    /** The list an order forces on its lines: its price category's, else the off-schedule one. */
    public function forcedListId(Order $order, bool $forNewLines = false): ?int
    {
        return $this->categoryListId($order) ?? ($order->offschedule_price_list_id ?: null);
    }

    public function categoryListId(Order $order): ?int
    {
        $row = Discount::where('order_id', $order->id)->where('type', 'price_category')->first();

        return $row ? PriceCategory::where('id', $row->price_category_id)->value('price_list_id') : null;
    }

    /**
     * A new order starts on the price category its order type names in the back office (Dine-in on the Standard list, Staff meals on
     * the Staff list…). Applied as a system adjustment, so it needs no one's permission and a waiter cannot take it off; a bound guest's
     * own category or a manager choosing another one replaces it. There are no lines yet, so nothing needs re-pricing.
     */
    public function applyOrderTypeDefault(Order $order): void
    {
        $code = (\App\Services\Sync\SyncConfig::orderTypeByCode($order->order_type_code)
            ?? \App\Services\Sync\SyncConfig::orderTypeFor((string) $order->order_type))['price_category'] ?? null;
        $cat = $code ? PriceCategory::where('external_code', $code)->where('is_active', true)->first() : null;
        if (! $cat) {
            return;
        }
        Discount::create([
            'order_id' => $order->id, 'type' => 'price_category', 'source' => 'auto', 'value' => 0, 'stackable' => true, 'sign' => -1, 'system' => true,
            'label' => $cat->name, 'kind' => 'category', 'price_category_id' => $cat->id, 'applied_by_staff_id' => $order->waiter_id,
        ]);
    }

    /** Re-prices every line that follows the order's lists (after a category or off-schedule change, or a merge). */
    public function repriceOrder(Order $order): void
    {
        $category = $this->categoryListId($order);
        $lines = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)
            ->whereNotNull('item_id')->where('is_split', false)->whereNull('price_list_override_id')->get();
        $items = Item::with(['prices', 'sizeScale.sizes'])->whereIn('id', $lines->pluck('item_id')->unique())->get()->keyBy('id');

        foreach ($lines as $line) {
            // A category re-prices everything; the off-schedule list only touches lines not yet sent.
            $forced = $category ?? ($line->status === OrderItem::NEW ? ($order->offschedule_price_list_id ?: null) : null);
            $p = $forced && ($item = $items->get($line->item_id)) ? $this->resolver->resolveOnList($item, $this->sizeId($item, $line), $forced) : null;
            if ($p) {
                $this->setPrice($line, (float) $p['price'], $p['price_list_id']);
            } else {
                $this->restore($line);
            }
        }
    }

    /** Off-schedule selling for the whole order (F_IPS, checked on the route). null = back to the schedule. */
    public function setOffSchedule(Order $order, Staff $staff, ?int $listId): void
    {
        if ($listId !== null && ! PriceList::where('id', $listId)->where('is_active', true)->exists()) {
            throw new ApiException('That price list is not available.', 'NOT_FOUND', 404);
        }
        $before = $order->offschedule_price_list_id;
        $order->update(['offschedule_price_list_id' => $listId]);
        $this->repriceOrder($order);
        $this->audit($order, $staff, ['offschedule_price_list_id' => $before], ['offschedule_price_list_id' => $listId]);
    }

    /** One line on a chosen list, or back to what the order would charge (F_IPS, checked on the route). */
    public function setLineList(Order $order, Staff $staff, int $lineId, ?int $listId): void
    {
        $line = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->find($lineId)
            ?? throw new ApiException('That item is not on this order.', 'NOT_FOUND', 404);
        if ($line->is_split || ! $line->item_id) {
            throw new ApiException('A half-and-half item has no single price list.', 'PRICE_LIST_NOT_APPLICABLE', 422);
        }
        $item = Item::with(['prices', 'sizeScale.sizes'])->find($line->item_id);
        $sizeId = $item ? $this->sizeId($item, $line) : null;
        $before = $line->price_list_override_id;

        if ($listId === null) {
            $line->update(['price_list_override_id' => null]);
            $forced = $this->forcedListId($order);
            $p = ($forced && $item ? $this->resolver->resolveOnList($item, $sizeId, $forced) : null) ?? ($item ? $this->resolver->resolve($item, $sizeId) : null);
            $p ? $this->setPrice($line, (float) $p['price'], $p['price_list_id'], false) : null;
            $line->update(['original_unit_price' => null, 'original_price_list_id' => null]);
        } else {
            if (! PriceList::where('id', $listId)->where('is_active', true)->exists()) {
                throw new ApiException('That price list is not available.', 'NOT_FOUND', 404);
            }
            $p = $item ? $this->resolver->resolveOnList($item, $sizeId, $listId) : null;
            if (! $p) {
                throw new ApiException("{$line->name} is not priced on that list.", 'NOT_PRICED_ON_LIST', 422);
            }
            $this->setPrice($line, (float) $p['price'], $p['price_list_id']);
            $line->update(['price_list_override_id' => $listId]);
        }
        $this->audit($order, $staff, ['line' => $lineId, 'price_list_override_id' => $before], ['line' => $lineId, 'price_list_override_id' => $listId]);
    }

    /**
     * What the screen needs to draw the price-list controls. They hide when no active non-default list has
     * changed within the window, unless the order already uses one.
     *
     * @return array{visible: bool, offschedule: ?int, lists: list<array<string, mixed>>}
     */
    public function controls(Order $order): array
    {
        $hours = (int) config('pos.discounts.price_list_change_window_hours', 24);
        $lists = PriceList::where('is_active', true)->where('is_default', false)->orderByDesc('priority')->get();
        $recent = $lists->contains(fn (PriceList $l) => $l->updated_at && $l->updated_at->gt(now()->subHours($hours)));
        $inUse = $order->offschedule_price_list_id
            || OrderItem::where('order_id', $order->id)->whereNotNull('price_list_override_id')->exists();

        return [
            'visible' => $lists->isNotEmpty() && ($recent || $inUse),
            'offschedule' => $order->offschedule_price_list_id,
            'lists' => $lists->map(fn (PriceList $l) => [
                'id' => $l->id, 'code' => $l->code, 'name' => $l->name,
                'on_schedule_now' => PriceResolver::isScheduledAt($l, now()),
            ])->values()->all(),
        ];
    }

    private function sizeId(Item $item, OrderItem $line): ?int
    {
        return $line->size_name && $item->sizeScale ? $item->sizeScale->sizes->firstWhere('name', $line->size_name)?->id : null;
    }

    private function setPrice(OrderItem $line, float $price, int $listId, bool $keepOriginal = true): void
    {
        $attrs = ['unit_price' => $price, 'price_list_id' => $listId];
        if ($keepOriginal && $line->original_unit_price === null) {
            $attrs += ['original_unit_price' => $line->unit_price, 'original_price_list_id' => $line->price_list_id];
        }
        $line->update($attrs);
    }

    /** Puts back the price a line had before a category or off-schedule list touched it. */
    public function restore(OrderItem $line): void
    {
        if ($line->original_unit_price !== null) {
            $line->update([
                'unit_price' => $line->original_unit_price, 'price_list_id' => $line->original_price_list_id,
                'original_unit_price' => null, 'original_price_list_id' => null,
            ]);
        }
    }

    private function audit(Order $order, Staff $staff, array $before, array $after): void
    {
        AuditLogger::log(AuditEvents::PRICE_LIST_CHANGED_OFF_SCHEDULE, $order->id, [], $staff->id, $staff->id, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'before' => $before, 'after' => $after,
        ]);
    }
}
