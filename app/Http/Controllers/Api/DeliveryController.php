<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Orders\OrderService;
use App\Services\Delivery\DeliveryService;
use App\Services\Delivery\DeliverySettings;
use App\Services\Delivery\FeeEngine;
use App\Services\Delivery\Workload;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Delco orders: take-out orders with fulfilment = delivery, on the shared order core (items, discounts, payments and the
 * kitchen all work as for any order). The delivery status runs new -> dispatched -> delivered and is separate from the order's.
 */
class DeliveryController extends Controller
{
    /** Where an order is in its life, for the board: received, preparing, ready, dispatched, delivered (or collected). */
    public static function stage(Order $o): string
    {
        if ($o->delivered_at || $o->collected_at) {
            return 'delivered';
        }
        if ($o->delivery_status === 'dispatched') {
            return 'dispatched';
        }
        $st = $o->items()->where('is_modifier', false)->where('is_comment', false)->pluck('status');
        if ($st->isEmpty() || $st->contains('new')) {
            return 'draft';
        }
        if ($st->every(fn ($s) => in_array($s, ['ready', 'served'], true))) {
            return 'ready';
        }

        return $st->contains('cooking') || $st->contains('ready') ? 'preparing' : 'received';
    }

    private function svc(): DeliveryService
    {
        return app(DeliveryService::class);
    }

    private function row(Order $o, $couriers, $totals, $high = false): array
    {
        $pay = \App\Services\Payments\PaymentSummary::for($o, $totals->forOrder($o));
        $items = $o->items()->where('is_modifier', false)->where('is_comment', false)->where(fn ($q) => $q->whereNull('entry_source')->orWhere('entry_source', '!=', 'delivery_fee'))->pluck('status');
        $state = DeliveryService::state($o);
        $flags = DeliveryService::flags($o, $state);
        $stage = self::stage($o);

        return [
            'order_id' => $o->id, 'kind' => $o->fulfilment === 'delivery' ? 'delivery' : 'collection', 'mode' => $o->fulfilment === 'delivery' ? 'delivery' : 'pickup', 'customer' => $o->tab_name, 'phone' => $o->customer_phone,
            'address' => $o->delivery_address, 'zone' => $o->delivery_zone_code, 'out_of_zone' => $o->fulfilment === 'delivery' && FeeEngine::configured() && ! $o->delivery_zone_code && ! $o->delivery_zone_override,
            'status' => $o->delivery_status, 'stage' => $stage, 'state' => $state, 'state_label' => DeliveryService::LABELS[$state] ?? $state, 'order_status' => $o->status, 'taken_by' => $o->waiter?->name,
            'courier_id' => $o->courier_staff_id, 'courier' => $couriers[$o->courier_staff_id] ?? null, 'comment' => $o->delivery_comment,
            'opened_at' => $o->opened_at?->toIso8601String(), 'minutes_open' => $o->opened_at ? (int) $o->opened_at->diffInMinutes(now()) : null,
            'promised_at' => $o->promised_at?->toIso8601String(), 'late' => $flags['late'], 'return_overdue' => $flags['return_overdue'], 'problem' => $flags['problem'], 'problem_comment' => $o->problem_comment,
            'minutes_to_promise' => $o->promised_at && ! in_array($state, ['closed', 'cancelled', 'delivered'], true) ? (int) now()->diffInMinutes($o->promised_at, false) : null,
            'items' => $items->count(), 'items_ready' => $items->filter(fn ($s) => in_array($s, ['ready', 'served'], true))->count(),
            'dispatched_at' => $o->dispatched_at?->toIso8601String(), 'delivered_at' => ($o->delivered_at ?? $o->collected_at)?->toIso8601String(), 'return_due_at' => $o->return_due_at?->toIso8601String(), 'returned_at' => $o->returned_at?->toIso8601String(),
            'paid' => (float) $pay['total'] > 0 && (float) $pay['balance'] <= 0, 'paid_amount' => $pay['paid'], 'balance' => $pay['balance'], 'total' => $pay['total'], 'version' => (int) $o->delivery_version, 'revision' => (int) $o->revision,
            'scheduled' => $state === 'scheduled', 'prep_at' => $o->prep_at?->toIso8601String(), 'packed' => (bool) $o->packed_at, 'high_risk' => $high,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $closed = $request->query('view') === 'closed';
        $q = Order::where(function ($k) {
            $k->where('fulfilment', 'delivery')->orWhere('order_type', 'take_out');
        });
        if ($closed) {
            $q->where(fn ($w) => $w->whereIn('delivery_state', ['closed', 'cancelled'])->orWhere('status', 'voided')->orWhereNotNull('collected_at')->orWhere(fn ($c) => $c->where('status', 'closed')->whereNotNull('delivered_at')))
                ->where(fn ($w) => $w->where('closed_at', '>=', now()->subDays(2))->orWhere('delivery_closed_at', '>=', now()->subDays(2)))->orderByDesc('id')->limit(200);
        } else {
            $q->where(function ($q) {
                $q->whereIn('status', Order::LIVE)->orWhere(fn ($c) => $c->whereNull('delivered_at')->whereNull('collected_at')->where('status', 'closed')->where(fn ($d) => $d->whereNull('delivery_state')->orWhereNotIn('delivery_state', ['closed', 'cancelled']))->where('closed_at', '>=', now()->subDay()))
                    ->orWhere(fn ($c) => $c->whereIn('delivery_state', ['out', 'delivered', 'awaiting_dispatch', 'packed']))
                    ->orWhere('delivered_at', '>=', now()->subHours(3))->orWhere('collected_at', '>=', now()->subHours(3));
            })->where(fn ($w) => $w->whereNull('delivery_state')->orWhereNotIn('delivery_state', ['closed', 'cancelled']))->where('status', '!=', 'voided')->orderBy('id');
        }
        $orders = $q->with(['waiter:id,name'])->get();
        $couriers = Staff::whereIn('id', $orders->pluck('courier_staff_id')->filter())->pluck('name', 'id');
        $totals = app(\App\Services\Orders\TotalsService::class);
        $rows = $orders->map(fn (Order $o) => $this->row($o, $couriers, $totals))->values();
        $counts = ['preparing' => $rows->where('state', 'preparing')->count(), 'ready' => $rows->whereIn('state', ['ready', 'packed'])->count(), 'awaiting' => $rows->where('state', 'awaiting_dispatch')->count(),
            'out' => $rows->where('state', 'out')->count(), 'overdue' => $rows->where('return_overdue', true)->count(), 'problem' => $rows->where('problem', true)->count(), 'late' => $rows->where('late', true)->count(),
            'pickup' => $rows->where('mode', 'pickup')->count(), 'active' => $rows->count()];

        return response()->json(['ok' => true, 'orders' => $rows, 'counts' => $counts, 'couriers' => Staff::where('is_active', true)->orderBy('name')->get(['id', 'name']), 'now' => now()->toIso8601String(), 'view' => $closed ? 'closed' : 'active']);
    }

    /** Everything one order's panel shows: items, customer and address, timeline, payment, what blocks dispatch. */
    public function show(Request $request, Order $order): JsonResponse
    {
        $order->load('waiter:id,name');
        $totals = app(\App\Services\Orders\TotalsService::class);
        $couriers = Staff::whereIn('id', [$order->courier_staff_id])->pluck('name', 'id');
        $row = $this->row($order, $couriers, $totals);
        $closedView = in_array($row['state'], DeliveryService::TERMINAL, true) && ! $request->user()->hasPermission('PAYMENT_CLOSED_ORDER_VIEW');
        $lines = $order->items()->where('is_modifier', false)->where('is_comment', false)->orderBy('id')->get(['id', 'name', 'qty', 'unit_price', 'status', 'entry_source'])->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'qty' => (float) $l->qty, 'price' => (float) $l->unit_price, 'status' => $l->status, 'fee' => $l->entry_source === 'delivery_fee']);
        $events = \Illuminate\Support\Facades\DB::table('delivery_events')->where('order_id', $order->id)->orderBy('id')->get()->map(fn ($e) => ['type' => $e->type, 'at' => $e->occurred_at, 'actor' => $e->actor_id, 'reason' => $e->reason, 'payload' => $e->payload ? json_decode($e->payload, true) : null]);
        $staff = Staff::whereIn('id', $events->pluck('actor')->filter()->unique())->pluck('name', 'id');
        $cust = $order->delivery_customer_id ? \App\Models\Customer::find($order->delivery_customer_id) : null;
        $notes = $request->user()->hasPermission('DELIVERY_MANAGE') ? $order->delivery_notes : null;

        return response()->json(['ok' => true, 'order' => $row + ['address_notes' => $closedView ? null : $notes, 'items_list' => $lines, 'fee' => $order->delivery_fee_json, 'fee_cents' => $order->delivery_fee_cents,
            'policy' => DeliveryService::policy($order), 'problem_at' => $order->problem_at?->toIso8601String(), 'pod_type' => $order->pod_type, 'pack_bags' => $order->pack_bags, 'cancel_reason' => $order->cancel_reason_code, 'cancel_comment' => $order->cancel_comment,
            'customer_record' => $cust ? ['id' => $cust->id, 'name' => $cust->name, 'high_risk' => (bool) $cust->delivery_high_risk, 'risk_note' => $cust->delivery_risk_note] : null, 'financials_hidden' => $closedView],
            'checks' => $this->svc()->dispatchChecks($order), 'quote' => $this->svc()->quoteFor($order), 'drivers' => $this->svc()->drivers(),
            'timeline' => $events->map(fn ($e) => $e + ['actor_name' => $staff[$e['actor']] ?? null])->values()]);
    }

    /** What the screen needs to draw its forms: rules, zones, reasons, drivers, and what this person may do. */
    public function options(Request $request): JsonResponse
    {
        $u = $request->user();
        $perms = collect(['DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_EDIT', 'DELIVERY_ORDER_CANCEL', 'DELIVERY_ORDER_MANAGE', 'DELIVERY_PACK', 'DELIVERY_DRIVER_ASSIGN', 'DELIVERY_DRIVER_SELF_ASSIGN', 'DELIVERY_CLOSE', 'DELIVERY_ACTUAL_TIME_EDIT',
            'DELIVERY_PROBLEM_MANAGE', 'DELIVERY_HIGH_RISK_MANAGE', 'DELIVERY_ADDRESS_REFERENCE_EDIT', 'DELIVERY_DISCOUNT_APPLY', 'DELIVERY_EXCEPTION_APPROVE', 'PAYMENT_TAKE', 'REFUND', 'F_AOT'])->mapWithKeys(fn ($c) => [$c => $u->hasPermission($c)]);

        return response()->json(['ok' => true, 'settings' => DeliverySettings::get(), 'zones' => collect(FeeEngine::zones())->map(fn ($z) => ['code' => $z['code'], 'name' => $z['name'], 'areas' => $z['data']['areas'] ?? '', 'fee' => (float) ($z['data']['fee'] ?? 0)])->values(),
            'cancel_reasons' => DeliverySettings::reasons('cancel'), 'writeoff_reasons' => DeliverySettings::reasons('writeoff'), 'drivers' => $this->svc()->drivers(), 'can' => $perms, 'me' => $u->id,
            'currency' => config('pos.currency_symbol', config('pos.currency', ''))]);
    }

    public function workload(): JsonResponse
    {
        return response()->json(['ok' => true] + Workload::grid());
    }

    public function drivers(): JsonResponse
    {
        return response()->json(['ok' => true, 'drivers' => $this->svc()->drivers()]);
    }

    /** Find a customer by phone, name or card number, with their saved addresses and last delivery. */
    public function customers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $rows = \App\Models\Customer::where('is_active', true)->when($q !== '', function ($w) use ($q) {
            $digits = preg_replace('/\D/', '', $q);
            $w->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('card_number', $q)->when(strlen($digits) >= 3, fn ($y) => $y->orWhere('phone', 'like', "%{$digits}%")->orWhere('phone_normalised', 'like', "%{$digits}%")));
        })->orderBy('name')->limit(30)->get();
        $addr = \Illuminate\Support\Facades\DB::table('delivery_addresses')->whereIn('customer_id', $rows->pluck('id'))->where('is_active', true)->orderByDesc('is_default')->orderByDesc('last_used_at')->get()->groupBy('customer_id');

        return response()->json(['ok' => true, 'customers' => $rows->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'email' => $c->email, 'high_risk' => (bool) $c->delivery_high_risk, 'risk_note' => $c->delivery_risk_note,
            'addresses' => ($addr[$c->id] ?? collect())->map(fn ($a) => ['id' => $a->id, 'line' => DeliveryService::addressLine((array) $a), 'street' => $a->street, 'house' => $a->house, 'building' => $a->building, 'unit' => $a->unit, 'district' => $a->district, 'city' => $a->city, 'landmark' => $a->landmark, 'notes' => $a->notes, 'zone' => $a->zone_code, 'default' => (bool) $a->is_default])->values()])->values()]);
    }

    /** Mark or clear the high-risk flag on a customer. */
    public function risk(Request $request, \App\Models\Customer $customer): JsonResponse
    {
        if (! $request->user()->hasPermission('DELIVERY_HIGH_RISK_MANAGE')) {
            throw new ApiException("You don't have permission to do that (DELIVERY_HIGH_RISK_MANAGE).", 'FORBIDDEN', 403);
        }
        $in = $request->validate(['high_risk' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:255']]);
        if ($in['high_risk'] && mb_strlen(trim((string) ($in['note'] ?? ''))) < 3) {
            throw new ApiException('Say why this customer is high-risk.', 'REASON_REQUIRED', 422);
        }
        $was = (bool) $customer->delivery_high_risk;
        $customer->update(['delivery_high_risk' => (bool) $in['high_risk'], 'delivery_risk_note' => $in['high_risk'] ? trim((string) $in['note']) : null]);
        AuditLogger::log(AuditEvents::DELIVERY_STATUS, null, ['customer_id' => $customer->id, 'high_risk' => (bool) $in['high_risk'], 'was' => $was, 'note' => $in['note'] ?? null], null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    /** Zone and fee for a district, before an order exists. */
    public function zone(Request $request): JsonResponse
    {
        $z = FeeEngine::resolve($request->query('district'));
        $sub = (int) round(((float) $request->query('subtotal', 0)) * 100);

        return response()->json(['ok' => true, 'configured' => FeeEngine::configured(), 'zone' => $z ? ['code' => $z['code'], 'name' => $z['name']] : null, 'quote' => FeeEngine::quote($z['code'] ?? null, $sub)]);
    }

    public function store(Request $request): JsonResponse
    {
        $in = $request->validate([
            'mode' => ['nullable', 'in:delivery,pickup'], 'customer_id' => ['nullable', 'integer'], 'customer_name' => ['nullable', 'string', 'max:60'], 'customer_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable'], 'address_id' => ['nullable', 'integer'], 'address.street' => ['nullable', 'string', 'max:120'], 'guests' => ['nullable', 'integer', 'min:1', 'max:50'], 'guest_count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'promise_minutes' => ['nullable', 'integer', 'min:5', 'max:480'], 'promised_at' => ['nullable', 'date'], 'comment' => ['nullable', 'string', 'max:500'], 'risk_ack' => ['nullable', 'boolean'],
        ]);
        if (($in['mode'] ?? 'delivery') === 'delivery' && empty($in['customer_id']) && trim((string) ($in['customer_name'] ?? '')) === '' && DeliverySettings::get()['guest_policy'] !== 'allowed') {
            throw new ApiException('A customer name and phone number are needed for a delivery.', 'CUSTOMER_REQUIRED', 422);
        }
        $in['guests'] = $in['guests'] ?? $in['guest_count'] ?? 1;
        $r = $this->svc()->create($request->user(), $in);

        return response()->json(['ok' => true, 'order_id' => $r['order']->id, 'warnings' => $r['warnings'], 'version' => (int) $r['order']->delivery_version], 201);
    }

    /** One entry point for every lifecycle command; the order screen and the delivery board both call it. */
    public function command(Request $request, Order $order, string $command): JsonResponse
    {
        $u = $request->user();
        $v = $request->input('expected_version') !== null ? (int) $request->input('expected_version') : null;
        $svc = $this->svc();
        $reason = $request->input('reason');
        $o = match ($command) {
            'prepare' => $svc->startPreparation($u, $order->id, $v),
            'reprice' => $svc->reprice($u, $order->id, $v, $request->filled('fee') ? (int) round(((float) $request->input('fee')) * 100) : null, $reason),
            'reschedule' => $svc->reschedule($u, $order->id, (string) $request->validate(['promised_at' => ['required', 'date']])['promised_at'], $request->input('mode'), $reason, $v),
            'pack' => $svc->pack($u, $order->id, $request->filled('bags') ? (int) $request->input('bags') : null, $request->input('note'), $v),
            'unpack' => $svc->reopenPacking($u, $order->id, (string) $reason, $v),
            'assign' => $svc->assignDriver($u, $order->id, $request->filled('driver_id') ? (int) $request->input('driver_id') : null, $v),
            'dispatch' => $svc->dispatch($u, $order->id, $request->filled('driver_id') ? (int) $request->input('driver_id') : null, $v, $request->boolean('force'), ($request->input('pin') ?? $request->input('authorizer_pin')), $reason),
            'handover' => $svc->handover($u, $order->id, (int) $request->input('driver_id'), (string) $reason, $v),
            'delivered' => $svc->delivered($u, $order->id, $request->input('actual_at'), $request->input('note'), $request->input('pod_type'), $v),
            'return' => $svc->driverReturn($u, $order->id, $request->filled('cash') ? (int) round(((float) $request->input('cash')) * 100) : null, $request->input('note'), $v),
            'close' => $svc->close($u, $order->id, $request->input('pod_type'), $request->input('note'), $v),
            'reopen' => $svc->reopen($u, $order->id, (string) $reason, ($request->input('pin') ?? $request->input('authorizer_pin')), $v),
            'cancel' => $svc->cancel($u, $order->id, (string) $request->input('reason_code'), $request->input('comment'), $request->input('writeoff_code'), ($request->input('pin') ?? $request->input('authorizer_pin')), $v),
            'problem' => $svc->problem($u, $order->id, $request->boolean('clear') ? null : (string) $request->input('comment'), $v),
            'mode' => $svc->changeMode($u, $order->id, (string) $request->input('mode'), (array) $request->input('address', []), $v),
            default => throw new ApiException('Unknown delivery action.', 'UNKNOWN_ACTION', 404),
        };

        return response()->json(['ok' => true, 'state' => DeliveryService::state($o), 'version' => (int) $o->delivery_version]);
    }

    /** Legacy: the older board posted a status here. It now runs the same commands, so every rule applies. */
    public function status(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['status' => ['required', 'in:dispatched,delivered,collected'], 'courier_staff_id' => ['nullable', 'integer'], 'force' => ['nullable', 'boolean']]);
        $isDelivery = $order->fulfilment === 'delivery';
        if (! $isDelivery && ($order->order_type !== 'take_out' || $in['status'] !== 'collected')) {
            throw new ApiException('That is not a delivery order.', 'NOT_DELIVERY', 422);
        }
        if ($isDelivery && $in['status'] === 'collected') {
            throw new ApiException('A delivery is dispatched and delivered, not collected.', 'BAD_STATE', 409);
        }
        $svc = $this->svc();
        $u = $request->user();
        $o = $in['status'] === 'delivered' ? $svc->delivered($u, $order->id)
            : $svc->dispatch($u, $order->id, $in['courier_staff_id'] ?? null, null, ! empty($in['force']));

        return response()->json(['ok' => true, 'status' => $in['status'] === 'collected' ? 'collected' : $o->delivery_status, 'stage' => self::stage($o->refresh())]);
    }
}
