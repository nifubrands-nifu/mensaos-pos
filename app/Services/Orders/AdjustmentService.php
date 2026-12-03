<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\DiscountPreset;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceCategory;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * The one discount engine (Order Guide §20). Every discount, surcharge, coupon, flyer, price category,
 * service charge and the guest's-favour rounding is a row in `discounts`; a surcharge is a row with sign +1.
 * Amounts are never stored as hidden arithmetic: TotalsService works them out from the rows each time.
 *
 * Callers run inside OrderService::mutate, so the order is locked, the revision is checked and a failure
 * rolls the whole change back. Route middleware has already checked the base permission.
 */
class AdjustmentService
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly TotalsService $totals,
        private readonly Authorization $auth,
    ) {}

    // ------------------------------------------------------------------ guards

    /** Discounts can change until a guest bill prints; after that the bill must be voided (F_CCB). */
    public function assertOpen(Order $order): void
    {
        if ($order->isEditable()) {
            return;
        }
        if ($order->status === 'guest_bill_printed') {
            throw new ApiException('A guest bill is printed for this order. Void it first (needs F_CCB) to change discounts.', 'DISCOUNTS_BLOCKED', 409);
        }
        throw new ApiException($order->status === 'held' ? 'This order is on hold. Resume it first.' : 'This order is no longer open.', 'ORDER_NOT_EDITABLE', 409);
    }

    private function requireAny(Staff $staff, array $codes): void
    {
        $held = $staff->permissionCodes();
        if (! array_intersect($codes, $held)) {
            throw new ApiException("You don't have permission for this (".implode(' or ', $codes).').', 'FORBIDDEN', 403, ['required' => $codes]);
        }
    }

    // ------------------------------------------------------------------ manual discounts

    /** @param int[] $lineIds items to discount at the waiter's discretion; empty = the whole order */
    public function applyPreset(Order $order, Staff $staff, int $presetId, ?float $value, array $lineIds = []): void
    {
        $this->assertOpen($order);
        $p = DiscountPreset::where('is_active', true)->find($presetId) ?? throw new ApiException('That discount is not available.', 'NOT_FOUND', 404);

        if ($p->discretionary && ! config('pos.discounts.item_choice_at_waiters_discretion', true)) {
            throw new ApiException("Discounts at the waiter's discretion are switched off.", 'DISCRETIONARY_DISABLED', 422);
        }
        if ($lineIds && ! $p->discretionary) {
            throw new ApiException('This discount applies to the whole order only.', 'PRESET_ORDER_ONLY', 422);
        }

        $v = $p->value ?? $value;
        if ($v === null) {
            throw new ApiException('Enter the amount for this discount.', 'VALUE_REQUIRED', 422);
        }
        $this->assertValue($p->type, (float) $v);

        $scopes = $lineIds ? $this->headLines($order, $lineIds) : [null];
        foreach ($scopes as $itemId) {
            Discount::where('order_id', $order->id)->where('preset_id', $p->id)->where('order_item_id', $itemId)->delete();
            $row = new Discount([
                'order_id' => $order->id, 'order_item_id' => $itemId, 'type' => $p->type, 'source' => 'manual',
                'value' => round((float) $v, 2), 'stackable' => $p->stackable, 'sign' => $p->sign,
                'label' => $p->name, 'kind' => $p->discretionary ? 'discretionary' : 'manual', 'preset_id' => $p->id,
                'applied_by_staff_id' => $staff->id,
            ]);
            $this->assertStackable($order, $row);
            $this->save($order, $staff, $row);
        }
    }

    /** A custom percentage the cashier types, within the allowance a loyalty campaign granted, with a reason. Replaces an earlier custom discount on the order. */
    public function applyCustom(Order $order, Staff $staff, float $percent, string $reason, float $allowance): void
    {
        $this->assertOpen($order);
        $this->requireAny($staff, ['F_ID']);
        $reason = trim($reason);
        if ($allowance <= 0) {
            throw new ApiException('No campaign allows a custom discount on this order.', 'CUSTOM_NOT_ALLOWED', 422);
        }
        if (mb_strlen($reason) < 3) {
            throw new ApiException('Give the reason for the discount.', 'REASON_REQUIRED', 422);
        }
        $this->assertValue('percent', $percent);
        if ($percent > $allowance) {
            throw new ApiException('The most you may take off is '.rtrim(rtrim(number_format($allowance, 2), '0'), '.').'%.', 'ABOVE_ALLOWANCE', 422);
        }
        Discount::where('order_id', $order->id)->where('kind', 'custom')->delete();
        $row = new Discount(['order_id' => $order->id, 'type' => 'percent', 'source' => 'manual', 'value' => round($percent, 2), 'stackable' => true, 'sign' => -1,
            'label' => mb_substr('Custom: '.$reason, 0, 120), 'kind' => 'custom', 'detail' => ['reason' => $reason, 'allowance' => $allowance], 'applied_by_staff_id' => $staff->id]);
        $this->assertStackable($order, $row);
        $this->save($order, $staff, $row);
    }

    public function applyCoupon(Order $order, Staff $staff, string $number): void
    {
        $this->assertOpen($order);
        $c = Coupon::where('number', trim($number))->first();
        if (! $c || ! $c->is_active) {
            throw new ApiException('That coupon number is not valid.', 'COUPON_INVALID', 422);
        }
        if ($c->expires_at && $c->expires_at->isPast()) {
            throw new ApiException('That coupon has expired.', 'COUPON_EXPIRED', 422);
        }
        if (Discount::where('order_id', $order->id)->where('coupon_id', $c->id)->exists()) {
            throw new ApiException('That coupon is already on this order.', 'COUPON_ALREADY_APPLIED', 409);
        }
        $row = new Discount([
            'order_id' => $order->id, 'type' => 'coupon', 'source' => 'manual', 'value' => $c->value, 'stackable' => $c->stackable,
            'sign' => -1, 'label' => $c->name, 'kind' => 'coupon', 'coupon_id' => $c->id, 'detail' => ['mode' => $c->mode, 'number' => $c->number],
            'applied_by_staff_id' => $staff->id,
        ]);
        $this->assertStackable($order, $row);
        $this->save($order, $staff, $row);
    }

    /** N flyers need at least 2N qualifying units; the cheapest N units are free. A higher count replaces, a lower one must be removed first. */
    public function applyFlyer(Order $order, Staff $staff, int $count): void
    {
        $this->assertOpen($order);
        if ($count < 1 || $count > 50) {
            throw new ApiException('Enter how many flyers (1 to 50).', 'BAD_VALUE', 422);
        }
        $units = TotalsService::flyerUnits(OrderItem::where('order_id', $order->id)->get());
        if ($units < 2 * $count) {
            throw new ApiException("$count flyer".($count > 1 ? 's need' : ' needs').' at least '.(2 * $count)." qualifying items; this order has $units.", 'FLYER_NOT_ENOUGH_ITEMS', 422);
        }
        $existing = Discount::where('order_id', $order->id)->where('type', 'flyer')->first();
        if ($existing) {
            if ($count < (int) $existing->value) {
                throw new ApiException('A larger flyer discount is already applied. Remove it first, then enter the smaller number.', 'FLYER_COUNT_LOWER', 409);
            }
            if ($count === (int) $existing->value) {
                return;
            }
            $existing->delete();
        }
        $this->save($order, $staff, new Discount([
            'order_id' => $order->id, 'type' => 'flyer', 'source' => 'manual', 'value' => $count, 'stackable' => true, 'sign' => -1,
            'label' => 'Flyer ×'.$count, 'kind' => 'flyer', 'detail' => ['code' => config('pos.discounts.flyer_code', 'FL')],
            'applied_by_staff_id' => $staff->id,
        ]));
    }

    public function applyCategory(Order $order, Staff $staff, int $categoryId): void
    {
        $this->assertOpen($order);
        $cat = PriceCategory::where('is_active', true)->find($categoryId) ?? throw new ApiException('That price category is not available.', 'NOT_FOUND', 404);
        $existing = Discount::where('order_id', $order->id)->where('type', 'price_category')->first();
        if ($existing && $existing->customer_id) {
            throw new ApiException('A price category from a bound guest is already applied. Remove that guest first.', 'CATEGORY_ALREADY_APPLIED', 409);
        }
        $existing?->delete();
        $this->save($order, $staff, new Discount([
            'order_id' => $order->id, 'type' => 'price_category', 'source' => 'manual', 'value' => 0, 'stackable' => true, 'sign' => -1,
            'label' => $cat->name, 'kind' => 'category', 'price_category_id' => $cat->id, 'applied_by_staff_id' => $staff->id,
        ]));
        $this->pricing->repriceOrder($order);
    }

    // ------------------------------------------------------------------ customers

    /**
     * Links a guest to the order and applies what their card carries (a discount, or a price category).
     *
     * @param  array{card_number?: ?string, customer_id?: ?int, entry?: ?string, context?: ?string}  $in  entry: swipe | typed | lookup
     */
    public function bind(Order $order, Staff $staff, array $in, ?string $pin = null): void
    {
        $this->assertOpen($order);
        if (($in['context'] ?? null) === 'checkout') {
            throw new ApiException("A guest can't be checked in from the checkout screen.", 'BINDING_NOT_ALLOWED_AT_CHECKOUT', 422);
        }

        $authBy = null;
        if (! empty($in['card_number'])) {
            $c = Customer::where('card_number', trim($in['card_number']))->first();
            $entry = ($in['entry'] ?? 'swipe') === 'typed' ? 'typed' : 'swipe';
            if ($entry === 'typed') {
                if ($c && ! $c->allow_manual_entry) {
                    throw new ApiException('This card must be swiped; typing its number is not allowed.', 'CARD_SWIPE_REQUIRED', 422);
                }
                $authBy = $this->auth->require($staff, ['F_IDGC', 'F_IDCN'], $pin, 'enter a card number without swiping');
            }
        } elseif (! empty($in['customer_id'])) {
            $c = Customer::find((int) $in['customer_id']);
            $entry = 'lookup';
        } else {
            throw new ApiException('Swipe a card or choose a guest.', 'BAD_REQUEST', 422);
        }
        if (! $c || ! $c->is_active) {
            throw new ApiException('No active guest was found for that card.', 'CUSTOMER_NOT_FOUND', 404);
        }

        $bound = DB::table('order_customers')->where('order_id', $order->id)->pluck('customer_id');
        if ($bound->contains($c->id)) {
            throw new ApiException($c->name.' is already on this order.', 'ALREADY_BOUND', 409);
        }
        if ($bound->isNotEmpty() && ! config('pos.discounts.multi_binding', false)) {
            throw new ApiException('Another guest is already linked to this order. Remove them first.', 'CUSTOMER_ALREADY_BOUND', 409);
        }

        DB::table('order_customers')->insert(['order_id' => $order->id, 'customer_id' => $c->id]);
        $source = $entry === 'lookup' ? 'name' : 'card';

        if ($c->discount_percent !== null && $c->discount_percent > 0) {
            $row = new Discount([
                'order_id' => $order->id, 'type' => 'percent', 'source' => $source, 'value' => $c->discount_percent, 'stackable' => $c->stackable,
                'sign' => -1, 'label' => $c->name, 'kind' => $source === 'card' ? 'card' : 'name', 'customer_id' => $c->id,
                'applied_by_staff_id' => $staff->id,
            ]);
            $this->assertStackable($order, $row);
            $this->save($order, $staff, $row, $authBy);
        }
        if ($c->price_category_id) {
            $cat = PriceCategory::where('is_active', true)->find($c->price_category_id);
            if ($cat) {
                Discount::where('order_id', $order->id)->where('type', 'price_category')->where('system', true)->delete();   // the order type's default gives way to the guest's own
                if (Discount::where('order_id', $order->id)->where('type', 'price_category')->exists()) {
                    throw new ApiException('A price category is already applied to this order.', 'CATEGORY_ALREADY_APPLIED', 409);
                }
                $this->save($order, $staff, new Discount([
                    'order_id' => $order->id, 'type' => 'price_category', 'source' => $source, 'value' => 0, 'stackable' => true, 'sign' => -1,
                    'label' => $cat->name, 'kind' => 'category', 'customer_id' => $c->id, 'price_category_id' => $cat->id,
                    'applied_by_staff_id' => $staff->id,
                ]), $authBy);
                $this->pricing->repriceOrder($order);
            }
        }

        AuditLogger::log(AuditEvents::CUSTOMER_BOUND, $order->id, ['customer_id' => $c->id, 'entry' => $entry], $authBy?->id, $staff->id, [
            'entity_type' => 'customer', 'entity_id' => $c->id,
        ]);
    }

    /** Removing a bound guest removes every discount and price category tied to them. */
    public function unbind(Order $order, Staff $staff, int $customerId): void
    {
        $this->assertOpen($order);
        $this->requireAny($staff, ['F_ID', 'F_IDGC']);
        if (! DB::table('order_customers')->where('order_id', $order->id)->where('customer_id', $customerId)->delete()) {
            throw new ApiException('That guest is not on this order.', 'NOT_FOUND', 404);
        }
        $rows = Discount::where('order_id', $order->id)->where('customer_id', $customerId)->get();
        $hadCategory = $rows->contains('type', 'price_category');
        foreach ($rows as $r) {
            $r->delete();
        }
        $hadCategory && $this->pricing->repriceOrder($order);

        AuditLogger::log(AuditEvents::CUSTOMER_UNBOUND, $order->id, ['customer_id' => $customerId, 'rows_removed' => $rows->count()], null, $staff->id, [
            'entity_type' => 'customer', 'entity_id' => $customerId,
        ]);
    }

    // ------------------------------------------------------------------ removal, service charge, legacy

    public function remove(Order $order, Staff $staff, int $discountId): void
    {
        $this->assertOpen($order);
        $this->requireAny($staff, ['F_ID', 'F_IDGC']);
        $row = Discount::where('order_id', $order->id)->find($discountId) ?? throw new ApiException('That adjustment is not on this order.', 'NOT_FOUND', 404);
        if ($row->system) {
            throw new ApiException('This adjustment is applied automatically and cannot be removed.', 'SYSTEM_ADJUSTMENT', 403);
        }
        $row->delete();
        if ($row->kind === 'service') {
            $order->update(['service_declined' => true]);   // refused service stays refused
        }
        $row->type === 'price_category' && $this->pricing->repriceOrder($order);
        $this->auditRow(AuditEvents::DISCOUNT_REMOVED, $order, $staff, $row, null);
    }

    /** Switch the service charge to another configured rate, or null to remove it (service refused). */
    public function setServiceRate(Order $order, Staff $staff, ?float $rate): void
    {
        $this->assertOpen($order);
        $cfg = config('pos.discounts.service_charge');
        if (! ($cfg['enabled'] ?? false) || ! in_array($order->order_type, $cfg['order_types'] ?? [], true) || ! \App\Services\Sync\SyncConfig::serviceAllowedFor($order)) {
            throw new ApiException('There is no service charge on this kind of order.', 'SERVICE_CHARGE_DISABLED', 422);
        }
        $row = Discount::where('order_id', $order->id)->where('kind', 'service')->first();
        $before = $row?->value;

        if ($rate === null) {
            $row?->delete();
            $order->update(['service_declined' => true]);
        } else {
            if (! collect($cfg['rates'] ?? [])->contains(fn ($r) => abs((float) $r - $rate) < 0.001)) {
                throw new ApiException('That service rate is not one of the configured rates.', 'BAD_SERVICE_RATE', 422);
            }
            $order->update(['service_declined' => false]);
            if ($row) {
                $row->update(['value' => $rate, 'label' => $this->serviceLabel($rate)]);
            } else {
                $this->createService($order, $rate, $staff);
            }
        }
        AuditLogger::log(AuditEvents::SERVICE_CHARGE_CHANGED, $order->id, [], null, $staff->id, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'before' => ['rate' => $before], 'after' => ['rate' => $rate],
        ]);
    }

    /** The original two-percentage entry: replaces the order's manual percentage rows. */
    public function setLegacy(Order $order, Staff $staff, float $discountPct, float $surchargePct): void
    {
        $this->assertOpen($order);
        $before = ['discount_pct' => $order->adjustmentPct(-1), 'surcharge_pct' => $order->adjustmentPct(1)];
        Discount::where('order_id', $order->id)->whereNull('order_item_id')->where('kind', 'manual')->whereNull('preset_id')->where('type', 'percent')->delete();

        foreach ([[-1, $discountPct, 'Discount'], [1, $surchargePct, 'Surcharge']] as [$sign, $pct, $label]) {
            if ($pct > 0) {
                $row = new Discount([
                    'order_id' => $order->id, 'type' => 'percent', 'source' => 'manual', 'value' => round($pct, 2), 'stackable' => false,
                    'sign' => $sign, 'label' => $label, 'kind' => 'manual', 'applied_by_staff_id' => $staff->id,
                ]);
                $this->assertStackable($order, $row);
                $row->save();
            }
        }
        $after = ['discount_pct' => round($discountPct, 2), 'surcharge_pct' => round($surchargePct, 2)];
        AuditLogger::log(
            $discountPct > 0 || $surchargePct > 0 ? AuditEvents::DISCOUNT_APPLIED : AuditEvents::DISCOUNT_REMOVED,
            $order->id, [], null, $staff->id,
            ['entity_type' => 'order', 'entity_id' => $order->id, 'before' => $before, 'after' => $after]
        );
    }

    // ------------------------------------------------------------------ automatic rows

    /** Keeps the automatic rows true: the service charge, and the guest's-favour rounding as a non-deletable system row. */
    public function sync(Order $order): void
    {
        if (! $order->isLive()) {
            return;
        }
        $hasItems = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->exists();

        // Service charge: added when the first item lands, dropped again if the order empties.
        $cfg = config('pos.discounts.service_charge');
        if (($cfg['enabled'] ?? false) && in_array($order->order_type, $cfg['order_types'] ?? [], true) && \App\Services\Sync\SyncConfig::serviceAllowedFor($order)) {
            $svc = Discount::where('order_id', $order->id)->where('kind', 'service')->first();
            if ($hasItems && ! $svc && ! $order->service_declined) {
                $this->createService($order, (float) ($cfg['rates'][0] ?? 0), null);
            } elseif (! $hasItems && $svc && $svc->source === 'auto') {
                $svc->delete();
            }
        }

        // Rounding in the guest's favour.
        $row = Discount::where('order_id', $order->id)->where('type', 'rounding')->first();
        if (! config('pos.discounts.rounding_in_guests_favour', false) || ! $hasItems) {
            $row?->delete();

            return;
        }
        $row ??= Discount::create([
            'order_id' => $order->id, 'type' => 'rounding', 'source' => 'auto', 'value' => 0, 'stackable' => true, 'sign' => -1,
            'label' => "Rounding in guest's favour", 'kind' => 'rounding', 'system' => true,
        ]);
        $t = $this->totals->compute(OrderItem::where('order_id', $order->id)->get(), 0.0, 0.0, Discount::where('order_id', $order->id)->get());
        $cents = TotalsService::cents($t['rounding']);
        if (TotalsService::cents($row->value) !== $cents) {
            $row->update(['value' => $cents / 100]);
        }
    }

    /** Merges: discounts, bindings and price categories never survive; prices go back to what the lines had. */
    public function clearAll(Order $order): void
    {
        \App\Models\OrderLoyalty::where('order_id', $order->id)->delete();
        foreach (OrderItem::where('order_id', $order->id)->whereNotNull('original_unit_price')->get() as $line) {
            $this->pricing->restore($line);
        }
        DB::table('order_customers')->where('order_id', $order->id)->delete();
        Discount::where('order_id', $order->id)->delete();
        $order->update(['service_declined' => false, 'offschedule_price_list_id' => null]);
    }

    // ------------------------------------------------------------------ presentation

    /**
     * The rows as the screen lists them, each with its server-computed amount.
     *
     * @param  array<string, mixed>  $totals  TotalsService output for the same order
     * @return array{rows: list<array<string, mixed>>, bindings: list<array<string, mixed>>}
     */
    public function present(Order $order, array $totals): array
    {
        $amounts = $totals['row_amounts'] ?? [];
        $rows = Discount::where('order_id', $order->id)->orderBy('id')->get()->map(function (Discount $d) use ($amounts) {
            $effect = $amounts[$d->id] ?? 0;

            return [
                'id' => $d->id, 'kind' => $d->kind, 'type' => $d->type, 'math' => $d->math(), 'label' => $d->label,
                'sign' => $d->isSurcharge() ? 1 : -1, 'value' => (float) $d->value, 'amount' => TotalsService::fmt(abs($effect)),
                'line' => $d->order_item_id, 'customer' => $d->customer_id, 'system' => (bool) $d->system,
                'removable' => ! $d->system, 'code' => $d->detail['code'] ?? null,
            ];
        })->all();

        $ids = DB::table('order_customers')->where('order_id', $order->id)->pluck('customer_id');
        $bindings = Customer::whereIn('id', $ids)->get()->map(fn (Customer $c) => [
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone,
            'card' => $c->card_number ? '••••'.substr($c->card_number, -4) : null,
        ])->values()->all();

        return ['rows' => $rows, 'bindings' => $bindings];
    }

    // ------------------------------------------------------------------ internals

    private function assertValue(string $type, float $v): void
    {
        if ($type === 'percent' ? ($v <= 0 || $v > 100) : $v <= 0) {
            throw new ApiException($type === 'percent' ? 'A percentage must be above 0 and at most 100.' : 'An amount must be above 0.', 'BAD_VALUE', 422);
        }
    }

    /** Percentage discounts stack only when both are marked stackable (cash discounts and surcharges always do). */
    private function assertStackable(Order $order, Discount $new, ?int $itemId = null): void
    {
        if ($new->isSurcharge() || $new->math() !== 'percent') {
            return;
        }
        $itemId ??= $new->order_item_id;
        $clash = Discount::where('order_id', $order->id)->where('order_item_id', $itemId)->where('sign', '<', 0)->get()
            ->first(fn (Discount $d) => $d->math() === 'percent' && (! $d->stackable || ! $new->stackable));
        if ($clash) {
            throw new ApiException("{$new->label} can't be combined with {$clash->label}. Remove one first.", 'DISCOUNT_NOT_STACKABLE', 409);
        }
    }

    /** @return list<int> */
    private function headLines(Order $order, array $lineIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $lineIds)));
        $found = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->whereIn('id', $ids)->pluck('id')->all();
        if (count($found) !== count($ids)) {
            throw new ApiException('One of those items is not on this order.', 'NOT_FOUND', 404);
        }

        return $ids;
    }

    private function save(Order $order, Staff $staff, Discount $row, ?Staff $authBy = null): void
    {
        $row->save();
        $this->auditRow(AuditEvents::DISCOUNT_APPLIED, $order, $staff, null, $row, $authBy);
    }

    private function auditRow(string $event, Order $order, Staff $staff, ?Discount $before, ?Discount $after, ?Staff $authBy = null): void
    {
        $shape = fn (?Discount $d) => $d ? array_filter([
            'id' => $d->id, 'kind' => $d->kind, 'type' => $d->type, 'sign' => $d->sign, 'value' => $d->value, 'label' => $d->label,
            'order_item_id' => $d->order_item_id, 'customer_id' => $d->customer_id,
        ], fn ($v) => $v !== null) : null;

        AuditLogger::log($event, $order->id, [], $authBy?->id, $staff->id, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'before' => $shape($before), 'after' => $shape($after),
        ]);
    }

    private function createService(Order $order, float $rate, ?Staff $staff): void
    {
        if ($rate <= 0) {
            return;
        }
        Discount::create([
            'order_id' => $order->id, 'type' => 'percent', 'source' => 'auto', 'value' => $rate, 'stackable' => true, 'sign' => 1,
            'label' => $this->serviceLabel($rate), 'kind' => 'service', 'applied_by_staff_id' => $staff?->id,
        ]);
    }

    private function serviceLabel(float $rate): string
    {
        return 'Service charge '.rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.').'%';
    }
}
