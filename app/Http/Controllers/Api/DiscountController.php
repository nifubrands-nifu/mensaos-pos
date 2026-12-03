<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DiscountPreset;
use App\Models\Order;
use App\Models\PriceCategory;
use App\Services\AuditLogger;
use App\Services\Orders\AdjustmentService;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use App\Services\Orders\PricingService;
use App\Support\AuditEvents;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Discounts, surcharges, customers, price categories and off-schedule selling (Phase 7). */
class DiscountController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly OrderPresenter $presenter,
        private readonly AdjustmentService $adjust,
        private readonly PricingService $pricing,
    ) {}

    private function respond(Request $request, Order $order, Closure $change): JsonResponse
    {
        $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        // Each service call checks the order state itself so a printed guest bill gets its own message.
        $updated = $this->orders->mutate($order->id, (int) $request->input('revision'), $request->user(), $change, false);

        return response()->json(['ok' => true, 'order' => $this->presenter->present($updated, $request->user())]
            + ($this->orders->notices ? ['notices' => $this->orders->notices] : []));
    }

    /** What the Discount/Surcharge dialog can offer. */
    public function options(): JsonResponse
    {
        $svc = config('pos.discounts.service_charge');

        return response()->json(['ok' => true,
            'presets' => DiscountPreset::where('is_active', true)->orderBy('position')->orderBy('id')->get()->map(fn ($p) => [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'type' => $p->type, 'value' => $p->value,
                'sign' => $p->sign, 'discretionary' => $p->discretionary, 'stackable' => $p->stackable,
            ])->values(),
            'categories' => PriceCategory::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name'])->values(),
            'service' => ['enabled' => (bool) $svc['enabled'], 'rates' => array_values($svc['rates'] ?? [])],
            'multi_binding' => (bool) config('pos.discounts.multi_binding'),
            'item_discretion' => (bool) config('pos.discounts.item_choice_at_waiters_discretion'),
            'flyer_code' => config('pos.discounts.flyer_code'),
            'loyalty' => \App\Services\Loyalty\LoyaltyDesk::plugin() !== null,
        ]);
    }

    // ------------------------------------------------------------------ customers

    public function customers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $rows = Customer::where('is_active', true)
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%$q%")->orWhere('phone', 'like', "%$q%")))
            ->orderBy('name')->limit(30)->get();

        return response()->json(['ok' => true, 'customers' => $rows->map(fn ($c) => [
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone,
            'discount_percent' => $c->discount_percent, 'has_category' => (bool) $c->price_category_id,
        ])->values()]);
    }

    /** The one piece of master data the POS still writes: a new guest (name, phone, optional card number). */
    public function createCustomer(Request $request): JsonResponse
    {
        $in = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'card_number' => ['nullable', 'string', 'max:40', 'unique:customers,card_number'],
        ]);
        $c = Customer::create(['name' => trim($in['name']), 'phone' => $in['phone'] ?? null, 'card_number' => $in['card_number'] ?? null]);
        AuditLogger::log(AuditEvents::CUSTOMER_CREATED, null, [], null, $request->user()->id, [
            'entity_type' => 'customer', 'entity_id' => $c->id, 'after' => ['name' => $c->name, 'phone' => $c->phone],
        ]);

        return response()->json(['ok' => true, 'customer' => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone]], 201);
    }

    // ------------------------------------------------------------------ order adjustments

    public function preset(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'preset_id' => ['required', 'integer'], 'value' => ['nullable', 'numeric'],
            'line_ids' => ['nullable', 'array', 'max:50'], 'line_ids.*' => ['integer'],
        ]);

        return $this->respond($request, $order, fn (Order $o) => $this->adjust->applyPreset(
            $o, $request->user(), (int) $in['preset_id'], isset($in['value']) ? (float) $in['value'] : null, $in['line_ids'] ?? []
        ));
    }

    public function coupon(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['number' => ['required', 'string', 'max:40']]);

        return $this->respond($request, $order, fn (Order $o) => $this->adjust->applyCoupon($o, $request->user(), $in['number']));
    }

    public function flyer(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['count' => ['required', 'integer', 'min:1', 'max:50']]);

        return $this->respond($request, $order, fn (Order $o) => $this->adjust->applyFlyer($o, $request->user(), (int) $in['count']));
    }

    public function category(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['category_id' => ['required', 'integer']]);

        return $this->respond($request, $order, fn (Order $o) => $this->adjust->applyCategory($o, $request->user(), (int) $in['category_id']));
    }

    public function remove(Request $request, Order $order, int $discount): JsonResponse
    {
        return $this->respond($request, $order, fn (Order $o) => $this->adjust->remove($o, $request->user(), $discount));
    }

    public function serviceCharge(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['rate' => ['nullable', 'numeric', 'min:0', 'max:100']]);
        $rate = isset($in['rate']) && (float) $in['rate'] > 0 ? (float) $in['rate'] : null;

        return $this->respond($request, $order, fn (Order $o) => $this->adjust->setServiceRate($o, $request->user(), $rate));
    }

    public function bind(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'card_number' => ['nullable', 'string', 'max:40'], 'customer_id' => ['nullable', 'integer'],
            'entry' => ['nullable', 'in:swipe,typed,lookup'], 'context' => ['nullable', 'in:order,checkout'],
            'authorizer_pin' => ['nullable', 'string', 'max:12'],
        ]);

        return $this->respond($request, $order, fn (Order $o) => $this->adjust->bind($o, $request->user(), $in, $in['authorizer_pin'] ?? null));
    }

    public function unbind(Request $request, Order $order, int $customer): JsonResponse
    {
        return $this->respond($request, $order, fn (Order $o) => $this->adjust->unbind($o, $request->user(), $customer));
    }

    // ------------------------------------------------------------------ price lists (F_IPS on the routes)

    public function offSchedule(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['price_list_id' => ['nullable', 'integer']]);

        return $this->respond($request, $order, function (Order $o) use ($request, $in) {
            $this->adjust->assertOpen($o);
            $this->pricing->setOffSchedule($o, $request->user(), $in['price_list_id'] ?? null);
        });
    }

    public function linePriceList(Request $request, Order $order, int $line): JsonResponse
    {
        $in = $request->validate(['price_list_id' => ['nullable', 'integer']]);

        return $this->respond($request, $order, function (Order $o) use ($request, $in, $line) {
            $this->adjust->assertOpen($o);
            $this->pricing->setLineList($o, $request->user(), $line, $in['price_list_id'] ?? null);
        });
    }
}
