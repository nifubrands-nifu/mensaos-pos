<?php

namespace App\Services\Delivery;

use App\Exceptions\ApiException;
use App\Models\Catalog\Item;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\AuditLogger;
use App\Services\Orders\Authorization;
use App\Services\Orders\OrderService;
use App\Services\Orders\TotalsService;
use App\Services\Payments\PaymentSummary;
use App\Support\AuditEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The delivery and pickup lifecycle as explicit commands. Each one checks the permission, the state, the version the caller saw,
 * writes an append-only event, and never touches the payment ledger itself (payments and refunds stay with the payment service).
 *
 * States: draft, scheduled, preparing, ready, packed, awaiting_dispatch, out, delivered, closed, cancelled. "Return overdue" is a flag on
 * a delivered order, not a state of its own. While the kitchen works the state follows the items; the stored marker only holds the
 * steps the kitchen does not decide (scheduled, packed, awaiting dispatch, out, delivered, closed, cancelled).
 */
final class DeliveryService
{
    public const LABELS = ['draft' => 'Being taken', 'scheduled' => 'Scheduled', 'preparing' => 'In preparation', 'ready' => 'Ready', 'packed' => 'Packed', 'awaiting_dispatch' => 'Awaiting dispatch',
        'out' => 'Out for delivery', 'delivered' => 'Delivered, driver returning', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];

    public const TERMINAL = ['closed', 'cancelled'];

    // ------------------------------------------------------------------ reading

    public static function isDeliveryOrder(Order $o): bool
    {
        return $o->fulfilment === 'delivery' || $o->order_type === 'take_out';
    }

    public static function isDelivery(Order $o): bool
    {
        return $o->fulfilment === 'delivery';
    }

    /** @return array<int, string> statuses of the order's real lines */
    private static function itemStatuses(Order $o): \Illuminate\Support\Collection
    {
        return $o->items()->where('is_modifier', false)->where('is_comment', false)->where(fn ($q) => $q->whereNull('entry_source')->orWhere('entry_source', '!=', 'delivery_fee'))->pluck('status');
    }

    public static function state(Order $o): string
    {
        if ($o->status === 'voided' || $o->delivery_state === 'cancelled') {
            return 'cancelled';
        }
        if ($o->delivery_state === 'closed' || $o->delivery_closed_at || $o->collected_at) {
            return 'closed';
        }
        if (in_array($o->delivery_state, ['out', 'delivered', 'awaiting_dispatch', 'packed'], true)) {
            return $o->delivery_state;
        }
        if ($o->delivery_status === 'delivered' || $o->delivered_at) {   // orders taken before the lifecycle existed
            return 'delivered';
        }
        if ($o->delivery_status === 'dispatched') {
            return 'out';
        }
        if ($o->delivery_state === 'scheduled' && ! $o->prep_started_at) {
            return 'scheduled';
        }
        $st = self::itemStatuses($o);
        if ($st->isEmpty() || $st->contains('new')) {
            return $st->contains('new') && $st->count() > $st->filter(fn ($s) => $s === 'new')->count() ? 'preparing' : 'draft';
        }

        return $st->every(fn ($s) => in_array($s, ['ready', 'served'], true)) ? 'ready' : 'preparing';
    }

    /** @return array{late: bool, return_overdue: bool, problem: bool} */
    public static function flags(Order $o, ?string $state = null): array
    {
        $state ??= self::state($o);
        $active = ! in_array($state, self::TERMINAL, true);

        return [
            'late' => $active && ! in_array($state, ['out', 'delivered'], true) && $o->promised_at && $o->promised_at->isPast(),
            'return_overdue' => $state === 'delivered' && ! $o->returned_at && $o->return_due_at && $o->return_due_at->isPast(),
            'problem' => $active && (string) $o->problem_comment !== '',
        ];
    }

    public static function policy(Order $o): array
    {
        return (array) ($o->delivery_policy ?: []) + DeliverySettings::get();
    }

    // ------------------------------------------------------------------ plumbing

    private function need(Staff $s, string|array $codes): void
    {
        foreach ((array) $codes as $c) {
            if ($s->hasPermission($c)) {
                return;
            }
        }
        throw new ApiException("You don't have permission to do that (".implode(' or ', (array) $codes).').', 'FORBIDDEN', 403, ['required' => (array) $codes]);
    }

    /** A permission, or a PIN of someone who holds it (recorded as the approver). */
    private function approval(Staff $s, string $code, ?string $pin, string $action): ?Staff
    {
        return (new Authorization)->require($s, [$code], $pin, $action);
    }

    public function event(Order $o, string $type, Staff|int|null $actor, array $payload = [], ?string $reason = null, ?Staff $approver = null): void
    {
        $req = request();
        DB::table('delivery_events')->insert([
            'order_id' => $o->id, 'type' => $type, 'actor_id' => $actor instanceof Staff ? $actor->id : $actor, 'approver_id' => $approver?->id,
            'payload' => $payload ? json_encode($payload) : null, 'reason' => $reason ? mb_substr($reason, 0, 255) : null,
            'correlation_id' => $req?->attributes->get('correlation_id') ?? Str::lower(Str::random(16)), 'occurred_at' => now(),
        ]);
    }

    /** Locks the order for the length of a command and refuses a stale view of it. @param callable(Order): mixed $do */
    private function run(int $orderId, ?int $expected, callable $do): Order
    {
        return DB::transaction(function () use ($orderId, $expected, $do) {
            $o = Order::lockForUpdate()->findOrFail($orderId);
            if (! self::isDeliveryOrder($o)) {
                throw new ApiException('That is not a delivery or pickup order.', 'NOT_DELIVERY', 422);
            }
            if ($expected !== null && (int) $o->delivery_version !== $expected) {
                throw new ApiException('Someone changed this order while you had it open. Reload it and try again.', 'VERSION_CONFLICT', 409, ['version' => (int) $o->delivery_version]);
            }
            $do($o);
            $o->forceFill(['delivery_version' => (int) $o->delivery_version + 1])->save();

            return $o->refresh();
        });
    }

    private function terminalGuard(Order $o): void
    {
        if (in_array(self::state($o), self::TERMINAL, true)) {
            throw new ApiException('This order is '.strtolower(self::LABELS[self::state($o)]).' and can no longer be changed.', 'ORDER_TERMINAL', 409);
        }
    }

    private function audit(Order $o, string $from, string $to, Staff $by, array $more = [], ?Staff $approver = null): void
    {
        AuditLogger::log(AuditEvents::DELIVERY_STATUS, $o->id, ['from' => $from, 'to' => $to] + $more, $approver?->id, $by->id);
    }

    // ------------------------------------------------------------------ phone, customers, addresses

    public static function normalisePhone(?string $raw): ?string
    {
        $d = preg_replace('/[^\d+]/', '', (string) $raw);
        if ($d === '' || $d === null) {
            return null;
        }
        $digits = ltrim($d, '+');
        if (strlen($digits) < 7 || preg_match('/^(\d)\1+$/', $digits)) {
            throw new ApiException('Enter a real phone number (a placeholder like 0000000 is not accepted).', 'BAD_PHONE', 422);
        }
        $dial = (string) config('pos.delivery.default_dial', '254');
        if (str_starts_with($d, '+')) {
            return '+'.$digits;
        }
        if (str_starts_with($digits, '0')) {
            return '+'.$dial.substr($digits, 1);
        }

        return str_starts_with($digits, $dial) ? '+'.$digits : '+'.$dial.$digits;
    }

    /** @return array<string, ?string> */
    public static function cleanAddress(array $a): array
    {
        $f = fn ($k, $n) => isset($a[$k]) && trim((string) $a[$k]) !== '' ? mb_substr(trim((string) $a[$k]), 0, $n) : null;

        return ['street' => $f('street', 120), 'house' => $f('house', 40), 'building' => $f('building', 60), 'unit' => $f('unit', 40), 'district' => $f('district', 80), 'city' => $f('city', 80),
            'landmark' => $f('landmark', 120), 'notes' => $f('notes', 500)];
    }

    public static function addressLine(array $a): string
    {
        return implode(', ', array_filter([trim(($a['house'] ?? '').' '.($a['street'] ?? '')), $a['building'] ?? null, $a['unit'] ? 'Unit '.$a['unit'] : null, $a['landmark'] ?? null, $a['district'] ?? null, $a['city'] ?? null]));
    }

    // ------------------------------------------------------------------ create

    /**
     * @param  array<string, mixed>  $in  mode, customer_id, customer_name, customer_phone, address{...} | address (text), address_id, promised_at | promise_minutes, comment, guests, risk_ack
     * @return array{order: Order, warnings: list<string>}
     */
    public function create(Staff $by, array $in): array
    {
        $this->need($by, ['DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_MANAGE']);
        $cfg = DeliverySettings::get();
        $mode = ($in['mode'] ?? 'delivery') === 'pickup' ? 'pickup' : 'delivery';
        $name = trim((string) ($in['customer_name'] ?? ''));
        $phone = self::normalisePhone($in['customer_phone'] ?? null);
        $guestOk = $cfg['guest_policy'] === 'allowed' || ($cfg['guest_policy'] === 'pickup_only' && $mode === 'pickup');
        if (! empty($in['customer_id'])) {
            $cust = Customer::where('is_active', true)->find((int) $in['customer_id']) ?? throw new ApiException('That customer was not found.', 'CUSTOMER_NOT_FOUND', 404);
            $name = $name !== '' ? $name : $cust->name;
            $phone = $phone ?? self::normalisePhone($cust->phone);
        } else {
            $cust = null;
            if (! $guestOk && ($name === '' || ! $phone)) {
                throw new ApiException('A customer name and phone number are needed for this order.', 'CUSTOMER_REQUIRED', 422);
            }
            if ($mode === 'delivery' && ! $phone) {
                throw new ApiException('A phone number is needed so the driver can reach the customer.', 'CUSTOMER_REQUIRED', 422);
            }
            if ($phone && $name !== '' && ($cust = Customer::where('phone_normalised', $phone)->first()) === null) {
                $cust = Customer::create(['name' => $name, 'phone' => $in['customer_phone'], 'phone_normalised' => $phone, 'is_active' => true]);
            }
        }
        if ($cust?->delivery_high_risk && empty($in['risk_ack'])) {
            throw new ApiException('This customer is marked high-risk for delivery.', 'HIGH_RISK', 409, ['risk_note' => $cust->delivery_risk_note, 'customer' => $cust->name]);
        }

        $addr = null;
        $warnings = [];
        if ($mode === 'delivery') {
            if (! empty($in['address_id'])) {
                $row = DB::table('delivery_addresses')->where('id', (int) $in['address_id'])->where('is_active', true)->first() ?? throw new ApiException('That saved address was not found.', 'ADDRESS_NOT_FOUND', 404);
                $addr = self::cleanAddress((array) $row) + ['id' => $row->id, 'zone_code' => $row->zone_code];
            } elseif (is_array($in['address'] ?? null)) {
                $addr = self::cleanAddress($in['address']);
            } else {
                $text = trim((string) ($in['address'] ?? ''));
                $addr = ['street' => $text !== '' ? mb_substr($text, 0, 120) : null] + self::cleanAddress([]);
            }
            if (! ($addr['street'] ?? null) && ! ($addr['landmark'] ?? null)) {
                throw new ApiException('Enter the delivery address: at least the street or a landmark.', 'ADDRESS_REQUIRED', 422);
            }
        }

        $promised = ! empty($in['promised_at']) ? Carbon::parse($in['promised_at']) : now()->addMinutes((int) ($in['promise_minutes'] ?? $cfg['default_promise_minutes']));
        if ($promised->lt(now()->subMinutes(2))) {
            throw new ApiException('The promised time has already passed.', 'BAD_TIME', 422);
        }
        $zone = $mode === 'delivery' ? FeeEngine::resolve($addr['district'] ?? null) : null;
        if ($mode === 'delivery' && FeeEngine::configured() && ! $zone) {
            $warnings[] = 'This address is outside every delivery zone. It can be taken, but cannot be dispatched until a manager approves it.';
        }
        $lead = $zone ? (int) ($zone['data']['lead_minutes'] ?? $cfg['default_lead_minutes']) : (int) $cfg['default_lead_minutes'];
        $future = $promised->gt(now()->addMinutes($lead + 10));

        $order = DB::transaction(function () use ($by, $mode, $name, $phone, $cust, $addr, $in, $cfg, $promised, $zone, $lead, $future) {
            $o = app(OrderService::class)->openNamed($by, 'take_out', $name !== '' ? $name : ($mode === 'pickup' ? 'Pickup' : 'Delivery'), $phone, (int) ($in['guests'] ?? 1), $mode === 'delivery' ? 'delivery' : null);
            $aid = null;
            if ($addr) {
                $aid = $addr['id'] ?? DB::table('delivery_addresses')->insertGetId($addr + ['customer_id' => $cust?->id, 'phone' => $phone, 'zone_code' => $zone['code'] ?? null, 'is_default' => ! $cust || ! DB::table('delivery_addresses')->where('customer_id', $cust->id)->exists(),
                    'is_active' => true, 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                DB::table('delivery_addresses')->where('id', $aid)->update(['last_used_at' => now()]);
            }
            $o->update([
                'fulfilment' => $mode, 'delivery_status' => $mode === 'delivery' ? 'new' : null, 'delivery_address' => $addr ? mb_substr(self::addressLine($addr), 0, 250) : null, 'delivery_address_id' => $aid,
                'delivery_notes' => $addr['notes'] ?? null, 'delivery_customer_id' => $cust?->id, 'delivery_zone_code' => $zone['code'] ?? null, 'promised_at' => $promised,
                'delivery_state' => $future ? 'scheduled' : null, 'prep_at' => $promised->copy()->subMinutes($lead), 'delivery_comment' => ! empty($in['comment']) ? mb_substr(trim((string) $in['comment']), 0, 500) : null,
                'delivery_policy' => ['payment_policy' => $cfg['payment_policy'], 'lead_minutes' => $lead, 'prep_mode' => $cfg['prep_mode'], 'packing_enabled' => (bool) $cfg['packing_enabled'], 'config_version' => $cfg['version']],
                'high_risk_ack_by_staff_id' => $cust?->delivery_high_risk ? $by->id : null, 'high_risk_ack_at' => $cust?->delivery_high_risk ? now() : null,
            ]);
            $this->event($o, 'order_created', $by, ['mode' => $mode, 'promised_at' => $promised->toIso8601String(), 'zone' => $zone['code'] ?? null, 'scheduled' => $future]);
            if ($cust) {
                $this->event($o, 'customer_attached', $by, ['customer_id' => $cust->id]);
            }
            if ($cust?->delivery_high_risk) {
                $this->event($o, 'high_risk_override', $by, ['note' => $cust->delivery_risk_note]);
            }
            if ($addr) {
                $this->event($o, 'address_changed', $by, ['address_id' => $aid, 'district' => $addr['district'] ?? null]);
            }
            $this->audit($o, 'none', $future ? 'scheduled' : 'draft', $by, ['mode' => $mode]);

            return $o->refresh();
        });

        return ['order' => $order, 'warnings' => $warnings];
    }

    // ------------------------------------------------------------------ fee

    /** @return array<string, mixed> the quote for the order as it stands now (does not change the order) */
    public function quoteFor(Order $o): array
    {
        if (! self::isDelivery($o)) {
            return FeeEngine::quote(null, 0) + ['applies' => false];
        }
        $t = app(TotalsService::class)->forOrder($o->load('items'));
        $fee = $o->items->firstWhere('entry_source', 'delivery_fee');
        $sub = TotalsService::cents($t['subtotal'] ?? $t['total']) - ($fee ? TotalsService::cents($fee->unit_price * $fee->qty) : 0);

        return FeeEngine::quote($o->delivery_zone_code, max(0, $sub)) + ['applies' => true, 'charged_cents' => (int) ($o->delivery_fee_cents ?? 0)];
    }

    /** Works the fee out again, snapshots it and puts it on the order as the configured delivery item. An explicit action: it never runs behind the operator's back after dispatch. */
    public function reprice(Staff $by, int $orderId, ?int $expected = null, ?int $manualCents = null, ?string $reason = null): Order
    {
        $this->need($by, ['DELIVERY_ORDER_EDIT', 'DELIVERY_ORDER_MANAGE']);
        if ($manualCents !== null) {
            $this->need($by, 'DELIVERY_DISCOUNT_APPLY');
            if (mb_strlen(trim((string) $reason)) < 3) {
                throw new ApiException('A reason is needed to override the delivery fee.', 'REASON_REQUIRED', 422);
            }
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $manualCents, $reason) {
            $this->terminalGuard($o);
            if (in_array(self::state($o), ['out', 'delivered'], true)) {
                throw new ApiException('The order has left. Its fee can no longer be changed.', 'BAD_STATE', 409);
            }
            $q = $this->quoteFor($o);
            $fee = $manualCents ?? $q['fee_cents'];
            $before = (int) ($o->delivery_fee_cents ?? 0);
            $cfg = DeliverySettings::get();
            $line = $o->items()->where('entry_source', 'delivery_fee')->first();
            $item = $cfg['fee_item_code'] !== '' ? Item::where('sku', $cfg['fee_item_code'])->first() : null;
            $charged = false;
            if ($fee > 0 && $item) {
                $price = number_format($fee / 100, 2, '.', '');
                $line ? $line->update(['unit_price' => $price]) : OrderItem::create(['order_id' => $o->id, 'item_id' => $item->id, 'name' => $item->name, 'qty' => 1, 'unit_price' => $price, 'status' => 'served', 'sent_at' => now(), 'served_at' => now(),
                    'created_by_staff_id' => $by->id, 'entry_source' => 'delivery_fee', 'course_no' => 1]);
                $charged = true;
            } elseif ($line) {
                $line->delete();
            }
            $o->forceFill(['delivery_fee_cents' => $fee, 'delivery_fee_json' => $q + ['manual' => $manualCents !== null, 'original_cents' => $q['fee_cents'], 'charged' => $charged, 'at' => now()->toIso8601String()], 'revision' => (int) $o->revision + 1])->save();
            $this->event($o, 'fee_recalculated', $by, ['before' => $before, 'after' => $fee, 'calculated' => $q['fee_cents'], 'charged' => $charged, 'zone' => $q['zone']], $reason);
        });
    }

    // ------------------------------------------------------------------ preparation

    public function startPreparation(Staff $by, int $orderId, ?int $expected = null, bool $auto = false): Order
    {
        $auto || $this->need($by, ['DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_MANAGE']);

        return $this->run($orderId, $expected, function (Order $o) use ($by, $auto) {
            $this->terminalGuard($o);
            if (in_array(self::state($o), ['out', 'delivered'], true)) {
                throw new ApiException('The order has already left.', 'BAD_STATE', 409);
            }
            if (self::isDelivery($o) && ($o->delivery_fee_cents === null) && FeeEngine::configured()) {
                $this->repriceInline($o, $by);
            }
            app(OrderService::class)->fire($o->refresh(), $by);   // kitchen tickets for the unsent items, exactly once
            $o->forceFill(['prep_started_at' => $o->prep_started_at ?? now(), 'delivery_state' => in_array($o->delivery_state, ['packed', 'awaiting_dispatch'], true) ? null : $o->delivery_state])->save();
            if ($o->delivery_state === 'scheduled') {
                $o->forceFill(['delivery_state' => null])->save();
            }
            $this->event($o, 'preparation_started', $by, ['auto' => $auto]);
            $this->audit($o, 'draft', 'preparing', $by, ['auto' => $auto]);
        });
    }

    private function repriceInline(Order $o, Staff $by): void
    {
        $q = $this->quoteFor($o);
        $cfg = DeliverySettings::get();
        $item = $cfg['fee_item_code'] !== '' ? Item::where('sku', $cfg['fee_item_code'])->first() : null;
        if ($q['fee_cents'] > 0 && $item && ! $o->items()->where('entry_source', 'delivery_fee')->exists()) {
            OrderItem::create(['order_id' => $o->id, 'item_id' => $item->id, 'name' => $item->name, 'qty' => 1, 'unit_price' => number_format($q['fee_cents'] / 100, 2, '.', ''), 'status' => 'served', 'sent_at' => now(), 'served_at' => now(),
                'created_by_staff_id' => $by->id, 'entry_source' => 'delivery_fee', 'course_no' => 1]);
        }
        $o->forceFill(['delivery_fee_cents' => $q['fee_cents'], 'delivery_fee_json' => $q + ['at' => now()->toIso8601String()]])->save();
        $this->event($o, 'fee_recalculated', $by, ['after' => $q['fee_cents'], 'zone' => $q['zone']]);
    }

    /** Releases scheduled orders whose preparation time has come (automatic mode). Run every minute. @return int orders released */
    public function releaseDue(): int
    {
        $n = 0;
        foreach (Order::where('delivery_state', 'scheduled')->whereNotNull('prep_at')->where('prep_at', '<=', now())->whereNull('prep_started_at')->get() as $o) {
            if (($o->delivery_policy['prep_mode'] ?? 'manual') !== 'auto' || ! $o->waiter) {
                continue;
            }
            try {
                $this->startPreparation($o->waiter, $o->id, null, true);
                $n++;
            } catch (\Throwable $e) {   // an order with nothing to send yet stays scheduled and is retried next minute
                if (! ($e instanceof ApiException && $e->errorCode === 'NOTHING_TO_SEND')) {
                    report($e);
                }
            }
        }

        return $n;
    }

    /** Change the promised time. Before cooking it just moves; once cooking has started the caller chooses: keep cooking, or delay it. */
    public function reschedule(Staff $by, int $orderId, string $promisedAt, ?string $mode, ?string $reason, ?int $expected = null): Order
    {
        $this->need($by, ['DELIVERY_ORDER_EDIT', 'DELIVERY_ORDER_MANAGE']);
        $at = Carbon::parse($promisedAt);
        if ($at->lt(now()->subMinutes(2))) {
            throw new ApiException('That time has already passed.', 'BAD_TIME', 422);
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $at, $mode, $reason) {
            $this->terminalGuard($o);
            if (in_array(self::state($o), ['out', 'delivered'], true)) {
                throw new ApiException('The order has already left; the time cannot be moved.', 'BAD_STATE', 409);
            }
            $cooking = $o->prep_started_at !== null && self::state($o) !== 'draft';
            if ($cooking && ! in_array($mode, ['continue', 'delay'], true)) {
                throw new ApiException('Cooking has started. Choose: keep cooking and only change the delivery time, or delay the cooking.', 'CHOOSE_MODE', 409, ['choices' => ['continue', 'delay']]);
            }
            $lead = (int) (($o->delivery_policy['lead_minutes'] ?? DeliverySettings::get()['default_lead_minutes']));
            $before = $o->promised_at?->toIso8601String();
            $upd = ['promised_at' => $at, 'prep_at' => $at->copy()->subMinutes($lead)];
            if ($cooking && $mode === 'delay') {
                if (mb_strlen(trim((string) $reason)) < 3) {
                    throw new ApiException('A reason is needed to delay the cooking: the kitchen work is cancelled and sent again later.', 'REASON_REQUIRED', 422);
                }
                $this->cancelKitchenWork($o, $by, trim((string) $reason));
                $upd += ['prep_started_at' => null, 'delivery_state' => 'scheduled'];
            } elseif (! $cooking && $at->gt(now()->addMinutes($lead + 10))) {
                $upd['delivery_state'] = 'scheduled';
            }
            $o->forceFill($upd)->save();
            $this->event($o, 'promised_time_changed', $by, ['from' => $before, 'to' => $at->toIso8601String(), 'mode' => $cooking ? $mode : null], $reason);
        });
    }

    /** Stops kitchen work that has not been cooked: queued stock goes back, a kitchen cancellation ticket is printed, the items return to "new". */
    private function cancelKitchenWork(Order $o, Staff $by, string $reason): void
    {
        $lines = $o->items()->where('is_modifier', false)->where('is_comment', false)->whereIn('status', ['queued', 'cooking'])->get();
        if ($lines->contains('status', 'cooking')) {
            throw new ApiException('A chef has already started on an item. It cannot be delayed; keep cooking and change only the delivery time.', 'COOKING_STARTED', 409);
        }
        $stock = new \App\Services\Orders\StockService;
        foreach ($lines as $l) {
            $stock->reverse($l, $by->id);
        }
        if ($lines->isNotEmpty()) {
            \App\Services\Kitchen\ProductionRouting::cancelTickets($o, $lines, ['order_id' => $o->id, 'cancel' => true, 'reason' => $reason, 'label' => 'Delivery '.$o->id], $by->id);
            \App\Models\PrintJob::where('order_id', $o->id)->where('kind', 'kitchen')->whereNull('bumped_at')->update(['bumped_at' => now(), 'bumped_by_staff_id' => $by->id]);
            OrderItem::whereIn('id', $lines->pluck('id'))->update(['status' => 'new', 'sent_at' => null]);
        }
        $this->event($o, 'kitchen_cancelled', $by, ['items' => $lines->pluck('name')->all()], $reason);
    }

    // ------------------------------------------------------------------ packing

    public function pack(Staff $by, int $orderId, ?int $bags, ?string $note, ?int $expected = null): Order
    {
        $this->need($by, ['DELIVERY_PACK', 'DELIVERY_ORDER_MANAGE']);

        return $this->run($orderId, $expected, function (Order $o) use ($by, $bags, $note) {
            if (! (self::policy($o)['packing_enabled'])) {
                throw new ApiException('Packing is not switched on for this outlet.', 'PACKING_OFF', 409);
            }
            if (self::state($o) !== 'ready') {
                throw new ApiException(self::state($o) === 'packed' ? 'This order is already packed.' : 'Only an order whose items are all ready can be packed.', 'BAD_STATE', 409);
            }
            $o->forceFill(['delivery_state' => 'packed', 'packed_at' => now(), 'packed_by_staff_id' => $by->id, 'pack_bags' => $bags, 'pack_note' => $note ? mb_substr(trim($note), 0, 200) : null])->save();
            $this->event($o, 'packed', $by, ['bags' => $bags, 'note' => $note]);
            $this->audit($o, 'ready', 'packed', $by);
        });
    }

    public function reopenPacking(Staff $by, int $orderId, string $reason, ?int $expected = null): Order
    {
        $this->need($by, ['DELIVERY_PACK', 'DELIVERY_ORDER_MANAGE']);
        if (mb_strlen(trim($reason)) < 3) {
            throw new ApiException('A reason is needed to reopen packing.', 'REASON_REQUIRED', 422);
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $reason) {
            if (! in_array(self::state($o), ['packed', 'awaiting_dispatch'], true)) {
                throw new ApiException('This order is not packed.', 'BAD_STATE', 409);
            }
            $o->forceFill(['delivery_state' => null, 'packed_at' => null, 'packed_by_staff_id' => null])->save();
            $this->event($o, 'packing_reopened', $by, [], $reason);
        });
    }

    // ------------------------------------------------------------------ drivers

    /** Drivers with their open jobs and whether they can be given an order now. @return list<array<string, mixed>> */
    public function drivers(): array
    {
        $cfg = DeliverySettings::get();
        $att = app(AttendanceService::class);
        $open = Order::whereNotNull('courier_staff_id')->whereIn('delivery_state', ['out', 'delivered'])->selectRaw('courier_staff_id, count(*) n')->groupBy('courier_staff_id')->pluck('n', 'courier_staff_id');
        $legacy = Order::whereNotNull('courier_staff_id')->whereNull('delivery_state')->where('delivery_status', 'dispatched')->selectRaw('courier_staff_id, count(*) n')->groupBy('courier_staff_id')->pluck('n', 'courier_staff_id');
        $out = [];
        foreach (Staff::where('is_active', true)->orderBy('name')->get() as $s) {
            if (! $s->hasPermission('DELIVERY_DRIVER')) {
                continue;
            }
            $onShift = $att->hasActiveSession($s->id);
            $n = (int) ($open[$s->id] ?? 0) + (int) ($legacy[$s->id] ?? 0);
            $max = (int) $cfg['driver_max_open'];
            $reason = ! $onShift && $cfg['require_shift'] ? 'Not on shift' : ($max > 0 && $n >= $max ? 'At the limit of '.$max.' open deliveries' : null);
            $out[] = ['id' => $s->id, 'name' => $s->name, 'on_shift' => $onShift, 'open_jobs' => $n, 'available' => $reason === null, 'reason' => $reason];
        }

        return $out;
    }

    private function driverFor(int $id): Staff
    {
        $d = Staff::where('is_active', true)->find($id) ?? throw new ApiException('Choose who delivers it.', 'COURIER_REQUIRED', 422);
        $row = collect($this->drivers())->firstWhere('id', $d->id);
        if (! $row) {
            throw new ApiException($d->name.' is not set up as a delivery driver.', 'DRIVER_INELIGIBLE', 422);
        }
        if (! $row['available']) {
            throw new ApiException($d->name.': '.$row['reason'].'.', $row['on_shift'] ? 'DRIVER_BUSY' : 'DRIVER_INELIGIBLE', 409);
        }

        return $d;
    }

    /** Pick a driver now, or pass null to "assign later": the order waits as Awaiting dispatch. */
    public function assignDriver(Staff $by, int $orderId, ?int $driverId, ?int $expected = null): Order
    {
        if ($driverId !== null && $driverId === $by->id) {
            $this->need($by, ['DELIVERY_DRIVER_SELF_ASSIGN', 'DELIVERY_DRIVER_ASSIGN']);
        } else {
            $this->need($by, 'DELIVERY_DRIVER_ASSIGN');
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $driverId) {
            $this->terminalGuard($o);
            if (! self::isDelivery($o)) {
                throw new ApiException('A pickup order has no driver.', 'NOT_DELIVERY', 422);
            }
            $state = self::state($o);
            if (in_array($state, ['out', 'delivered'], true)) {
                throw new ApiException('The order has already left. Use handover to change the driver.', 'BAD_STATE', 409);
            }
            $this->mustBeReadyToHold($o, $state);
            if ($driverId === null) {
                $this->closeAssignment($o, 'assign later');
                $o->forceFill(['courier_staff_id' => null, 'delivery_state' => 'awaiting_dispatch'])->save();
                $this->event($o, 'assign_later', $by);

                return;
            }
            $d = $this->driverFor($driverId);
            $this->closeAssignment($o, 'reassigned');
            DB::table('delivery_assignments')->insert(['order_id' => $o->id, 'driver_id' => $d->id, 'assigned_by' => $by->id, 'assigned_at' => now()]);
            $o->forceFill(['courier_staff_id' => $d->id, 'delivery_state' => 'awaiting_dispatch'])->save();
            $this->event($o, 'driver_assigned', $by, ['driver_id' => $d->id, 'driver' => $d->name]);
        });
    }

    private function mustBeReadyToHold(Order $o, string $state): void
    {
        if (! in_array($state, ['ready', 'packed', 'awaiting_dispatch'], true)) {
            throw new ApiException('The kitchen has not finished every item yet.', 'ITEMS_NOT_READY', 409);
        }
    }

    private function closeAssignment(Order $o, string $why, ?int $handoverTo = null): void
    {
        DB::table('delivery_assignments')->where('order_id', $o->id)->whereNull('released_at')->update(['released_at' => now(), 'release_reason' => $why, 'handover_to' => $handoverTo]);
    }

    /** What stops this order leaving now, or an empty list. @return list<array{code: string, message: string}> */
    public function dispatchChecks(Order $o): array
    {
        $out = [];
        $st = self::itemStatuses($o);
        if ($st->isEmpty() || $st->contains('new')) {
            $out[] = ['code' => 'UNSENT_ITEMS', 'message' => 'Send the items to the kitchen before handing the order over.'];
        } elseif (! $st->every(fn ($s) => in_array($s, ['ready', 'served'], true))) {
            $out[] = ['code' => 'ITEMS_NOT_READY', 'message' => 'The kitchen has not finished every item yet.'];
        }
        $p = self::policy($o);
        if ($p['packing_enabled'] && self::isDelivery($o) && ! $o->packed_at && ! in_array($o->delivery_state, ['awaiting_dispatch'], true)) {
            $out[] = ['code' => 'NOT_PACKED', 'message' => 'Pack the order first.'];
        }
        if (self::isDelivery($o) && FeeEngine::configured() && ! $o->delivery_zone_code && ! $o->delivery_zone_override && $p['out_of_area'] === 'block') {
            $out[] = ['code' => 'OUT_OF_AREA', 'message' => 'The address is outside every delivery zone. A manager must approve it.'];
        }
        if (($p['payment_policy'] ?? 'on_return') === 'at_dispatch') {
            $pay = PaymentSummary::for($o, app(TotalsService::class)->forOrder($o));
            if ((float) $pay['total'] > 0 && (float) $pay['balance'] > 0) {
                $out[] = ['code' => 'PAYMENT_REQUIRED', 'message' => 'This outlet takes payment before the driver leaves. Balance '.$pay['balance'].'.'];
            }
        }

        return $out;
    }

    public function dispatch(Staff $by, int $orderId, ?int $driverId, ?int $expected = null, bool $force = false, ?string $pin = null, ?string $overrideReason = null): Order
    {
        $approver = null;

        return $this->run($orderId, $expected, function (Order $o) use ($by, $driverId, $force, $pin, $overrideReason, &$approver) {
            $this->terminalGuard($o);
            $state = self::state($o);
            if (in_array($state, ['out', 'delivered'], true)) {
                throw new ApiException('This order was already dispatched.', 'BAD_STATE', 409);
            }
            $self = $driverId !== null && $driverId === $by->id;
            $this->need($by, ! self::isDelivery($o) ? ['DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_MANAGE', 'DELIVERY_DRIVER_ASSIGN'] : ($self ? ['DELIVERY_DRIVER_SELF_ASSIGN', 'DELIVERY_DRIVER_ASSIGN'] : ['DELIVERY_DRIVER_ASSIGN']));
            $driverId ??= $o->courier_staff_id;
            $checks = collect($this->dispatchChecks($o));
            $first = $checks->firstWhere('code', 'UNSENT_ITEMS');
            if ($first) {
                throw new ApiException($first['message'], 'UNSENT_ITEMS', 409);
            }
            if (self::isDelivery($o) && $driverId === null) {
                throw new ApiException('Choose who delivers it.', 'COURIER_REQUIRED', 422);
            }
            if ($c = $checks->firstWhere('code', 'ITEMS_NOT_READY')) {
                if (! $force) {
                    throw new ApiException($c['message'], 'ITEMS_NOT_READY', 409, ['can_force' => $by->hasPermission('F_AOT')]);
                }
                if (! $by->hasPermission('F_AOT')) {
                    throw new ApiException('Only a manager can hand over an order the kitchen has not finished.', 'FORBIDDEN', 403);
                }
            }
            foreach (['NOT_PACKED' => 409, 'PAYMENT_REQUIRED' => 409] as $code => $status) {
                if ($c = $checks->firstWhere('code', $code)) {
                    throw new ApiException($c['message'], $code, $status);
                }
            }
            if ($checks->firstWhere('code', 'OUT_OF_AREA')) {
                $approver = $this->approval($by, 'DELIVERY_EXCEPTION_APPROVE', $pin, 'dispatch outside the delivery zones');
                if (mb_strlen(trim((string) $overrideReason)) < 3) {
                    throw new ApiException('A reason is needed to dispatch outside the delivery zones.', 'REASON_REQUIRED', 422);
                }
                $o->forceFill(['delivery_zone_override' => true])->save();
                $this->event($o, 'zone_override', $by, ['address' => $o->delivery_address], $overrideReason, $approver);
            }
            if (self::isDelivery($o)) {
                $d = $this->driverFor((int) $driverId);
                $existing = DB::table('delivery_assignments')->where('order_id', $o->id)->whereNull('released_at')->where('driver_id', $d->id)->first();
                if ($existing) {
                    DB::table('delivery_assignments')->where('id', $existing->id)->update(['dispatched_at' => now()]);
                } else {
                    $this->closeAssignment($o, 'reassigned at dispatch');
                    DB::table('delivery_assignments')->insert(['order_id' => $o->id, 'driver_id' => $d->id, 'assigned_by' => $by->id, 'assigned_at' => now(), 'dispatched_at' => now()]);
                }
                $o->forceFill(['delivery_status' => 'dispatched', 'delivery_state' => 'out', 'courier_staff_id' => $d->id, 'dispatched_at' => now()])->save();
                OrderItem::where('order_id', $o->id)->where('status', 'ready')->update(['status' => 'served', 'served_at' => now()]);   // the food has left with the driver
                $this->event($o, 'dispatched', $by, ['driver_id' => $d->id, 'driver' => $d->name, 'forced' => $force && $checks->contains('code', 'ITEMS_NOT_READY')], null, $approver);
                $this->audit($o, $state, 'out', $by, ['courier_staff_id' => $d->id, 'forced' => $force && $checks->contains('code', 'ITEMS_NOT_READY')], $approver);
                try {   // the ticket goes with the driver; a printer problem never stops the dispatch
                    app(\App\Services\Devices\DeviceService::class)->forRole('receipt_printer') && app(\App\Services\Devices\PrintService::class)->queueDocument($o, 'delivery', $by->id);
                } catch (\Throwable $e) {
                    report($e);
                }
            } else {   // pickup: handing it over to the customer
                $o->forceFill(['collected_at' => now(), 'delivery_state' => 'closed', 'delivery_closed_at' => now(), 'delivery_closed_by_staff_id' => $by->id])->save();
                OrderItem::where('order_id', $o->id)->where('status', 'ready')->update(['status' => 'served', 'served_at' => now()]);
                $this->event($o, 'handed_over', $by);
                $this->audit($o, $state, 'closed', $by);
            }
        });
    }

    /** Hand an order that is already out to another driver. */
    public function handover(Staff $by, int $orderId, int $toDriverId, string $reason, ?int $expected = null): Order
    {
        $this->need($by, 'DELIVERY_DRIVER_ASSIGN');
        if (mb_strlen(trim($reason)) < 3) {
            throw new ApiException('A reason is needed to hand the order to another driver.', 'REASON_REQUIRED', 422);
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $toDriverId, $reason) {
            if (self::state($o) !== 'out') {
                throw new ApiException('Only an order that is out for delivery can be handed to another driver.', 'BAD_STATE', 409);
            }
            $d = $this->driverFor($toDriverId);
            $from = $o->courier_staff_id;
            $this->closeAssignment($o, 'handover: '.$reason, $d->id);
            DB::table('delivery_assignments')->insert(['order_id' => $o->id, 'driver_id' => $d->id, 'assigned_by' => $by->id, 'assigned_at' => now(), 'dispatched_at' => now()]);
            $o->forceFill(['courier_staff_id' => $d->id])->save();
            $this->event($o, 'driver_handover', $by, ['from' => $from, 'to' => $d->id, 'driver' => $d->name], $reason);
        });
    }

    // ------------------------------------------------------------------ delivered, return, close

    public function delivered(Staff $by, int $orderId, ?string $actualAt = null, ?string $note = null, ?string $podType = null, ?int $expected = null): Order
    {
        $this->need($by, ['DELIVERY_DRIVER_ASSIGN', 'DELIVERY_ORDER_MANAGE', 'DELIVERY_DRIVER', 'DELIVERY_CLOSE']);

        return $this->run($orderId, $expected, function (Order $o) use ($by, $actualAt, $note, $podType) {
            if (self::state($o) !== 'out') {
                throw new ApiException('Dispatch the order before marking it delivered.', 'BAD_STATE', 409);
            }
            $at = now();
            if ($actualAt) {
                $this->need($by, 'DELIVERY_ACTUAL_TIME_EDIT');
                $at = Carbon::parse($actualAt);
                if ($at->gt(now()->addMinute())) {
                    throw new ApiException('The delivery time cannot be in the future.', 'BAD_TIME', 422);
                }
                if ($o->dispatched_at && $at->lt($o->dispatched_at)) {
                    throw new ApiException('The delivery time cannot be before the order left ('.$o->dispatched_at->format('H:i').').', 'BAD_TIME', 422);
                }
            }
            $cfg = self::policy($o);
            $o->forceFill(['delivery_status' => 'delivered', 'delivery_state' => 'delivered', 'delivered_at' => $at, 'return_due_at' => $at->copy()->addMinutes((int) $cfg['return_minutes']),
                'pod_type' => $podType ?: $o->pod_type, 'pod_note' => $note ? mb_substr(trim($note), 0, 255) : $o->pod_note])->save();
            OrderItem::where('order_id', $o->id)->where('status', 'ready')->update(['status' => 'served', 'served_at' => now()]);
            $this->event($o, 'delivered', $by, ['actual_at' => $at->toIso8601String(), 'edited' => $actualAt !== null, 'pod' => $podType]);
            $this->audit($o, 'out', 'delivered', $by, ['actual_at' => $at->toIso8601String()]);
        });
    }

    public function driverReturn(Staff $by, int $orderId, ?int $cashCents, ?string $note, ?int $expected = null): Order
    {
        $this->need($by, ['DELIVERY_CLOSE', 'DELIVERY_DRIVER_ASSIGN', 'DELIVERY_ORDER_MANAGE']);

        return $this->run($orderId, $expected, function (Order $o) use ($by, $cashCents, $note) {
            if (self::state($o) !== 'delivered') {
                throw new ApiException('Only a delivered order has a driver returning.', 'BAD_STATE', 409);
            }
            if ($o->returned_at) {
                throw new ApiException('The driver is already back for this order.', 'BAD_STATE', 409);
            }
            $o->forceFill(['returned_at' => now(), 'return_cash_cents' => $cashCents, 'return_note' => $note ? mb_substr(trim($note), 0, 255) : null])->save();
            $this->closeAssignment($o, 'returned');
            $this->event($o, 'driver_returned', $by, ['cash_cents' => $cashCents, 'late' => $o->return_due_at && now()->gt($o->return_due_at)], $note);
        });
    }

    public function close(Staff $by, int $orderId, ?string $podType = null, ?string $podNote = null, ?int $expected = null): Order
    {
        $this->need($by, 'DELIVERY_CLOSE');

        return $this->run($orderId, $expected, function (Order $o) use ($by, $podType, $podNote) {
            $state = self::state($o);
            $cfg = self::policy($o);
            if (! ($state === 'delivered' || ($state === 'out' && $cfg['close_while_out']))) {
                throw new ApiException($state === 'out' ? 'The order is still out for delivery. Mark it delivered first.' : 'This order cannot be closed from here.', 'BAD_STATE', 409);
            }
            $pay = PaymentSummary::for($o, app(TotalsService::class)->forOrder($o));
            if ((float) $pay['total'] > 0 && (float) $pay['balance'] > 0) {
                throw new ApiException('The customer still owes '.$pay['balance'].'. Take the payment (or settle it to an account) before closing.', 'PAYMENT_OUTSTANDING', 409, ['balance' => $pay['balance']]);
            }
            if (self::isDelivery($o) && ($cfg['payment_policy'] ?? '') === 'on_return' && $state === 'delivered' && ! $o->returned_at) {
                throw new ApiException('Record that the driver is back (and any cash handed over) before closing.', 'DRIVER_NOT_RETURNED', 409);
            }
            $pod = $podType ?: $o->pod_type;
            if ($cfg['require_proof'] && ! $pod) {
                throw new ApiException('Proof of delivery is needed to close this order.', 'PROOF_REQUIRED', 409);
            }
            $o->forceFill(['delivery_state' => 'closed', 'delivery_closed_at' => now(), 'delivery_closed_by_staff_id' => $by->id, 'pod_type' => $pod, 'pod_note' => $podNote ? mb_substr(trim($podNote), 0, 255) : $o->pod_note])->save();
            if ($o->isLive()) {   // settled but the till order is still open (paid by account, for example)
                $o->update(['status' => 'closed', 'closed_at' => now(), 'active_table_id' => null, 'close_reason' => 'Delivery closed', 'closed_by_staff_id' => $by->id]);
            }
            $this->closeAssignment($o, 'closed');
            $this->event($o, 'closed', $by, ['pod' => $pod]);
            $this->audit($o, $state, 'closed', $by);
        });
    }

    /** A delivery closed by mistake goes back to delivered. The original close stays in the history; payments are not touched. */
    public function reopen(Staff $by, int $orderId, string $reason, ?string $pin = null, ?int $expected = null): Order
    {
        $approver = $this->approval($by, 'DELIVERY_EXCEPTION_APPROVE', $pin, 'reopen a closed delivery');
        if (mb_strlen(trim($reason)) < 3) {
            throw new ApiException('A reason is needed to reopen a closed delivery.', 'REASON_REQUIRED', 422);
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $reason, $approver) {
            if (self::state($o) !== 'closed' || ! self::isDelivery($o)) {
                throw new ApiException('Only a closed delivery can be reopened.', 'BAD_STATE', 409);
            }
            $o->forceFill(['delivery_state' => 'delivered', 'delivery_closed_at' => null, 'delivery_closed_by_staff_id' => null, 'returned_at' => null])->save();
            $this->event($o, 'reopened', $by, ['note' => 'The original close event is kept in this history.'], $reason, $approver);
            $this->audit($o, 'closed', 'delivered', $by, ['reopened' => true], $approver);
        });
    }

    // ------------------------------------------------------------------ cancel, problem, mode

    public function cancel(Staff $by, int $orderId, string $reasonCode, ?string $comment, ?string $writeoffCode, ?string $pin = null, ?int $expected = null): Order
    {
        $this->need($by, 'DELIVERY_ORDER_CANCEL');
        $reason = collect(DeliverySettings::reasons('cancel'))->firstWhere('code', $reasonCode) ?? throw new ApiException('Choose a cancellation reason.', 'REASON_REQUIRED', 422);
        if ($reason['requires_comment'] && mb_strlen(trim((string) $comment)) < 3) {
            throw new ApiException('This reason needs a comment.', 'REASON_REQUIRED', 422);
        }
        if ($writeoffCode !== null && $writeoffCode !== '' && ! collect(DeliverySettings::reasons('writeoff'))->firstWhere('code', $writeoffCode)) {
            throw new ApiException('Choose what happens to the food.', 'REASON_REQUIRED', 422);
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $reason, $comment, $writeoffCode, $pin) {
            $state = self::state($o);
            $this->terminalGuard($o);
            $approver = null;
            if (in_array($state, ['out', 'delivered'], true)) {   // a recall or a failed delivery: custody and cash are involved
                $approver = $this->approval($by, 'DELIVERY_EXCEPTION_APPROVE', $pin, 'cancel an order that has left');
            }
            // Paid orders: the refund goes through the payment service first (never deleted here).
            app(OrderService::class)->voidOrder($o->refresh(), $by, $reason['name'].($comment ? ': '.trim($comment) : ''), $pin, ['DELIVERY_ORDER_CANCEL']);
            $this->closeAssignment($o, 'cancelled');
            $o->forceFill(['delivery_state' => 'cancelled', 'cancel_reason_code' => $reason['code'], 'cancel_comment' => $comment ? mb_substr(trim($comment), 0, 255) : null, 'writeoff_reason_code' => $writeoffCode ?: null])->save();
            $this->event($o, 'cancelled', $by, ['reason' => $reason['code'], 'writeoff' => $writeoffCode, 'from' => $state], $comment, $approver);
            $this->audit($o, $state, 'cancelled', $by, ['reason' => $reason['code']], $approver);
        });
    }

    /** Mark or clear a problem. The comment locks once the order is closed or cancelled. */
    public function problem(Staff $by, int $orderId, ?string $comment, ?int $expected = null): Order
    {
        $this->need($by, 'DELIVERY_PROBLEM_MANAGE');
        if ($comment !== null && mb_strlen($comment) > 1000) {
            throw new ApiException('The problem comment can be at most 1,000 characters.', 'TOO_LONG', 422);
        }
        if ($comment !== null && mb_strlen(trim($comment)) < 3) {
            throw new ApiException('Say what the problem is.', 'REASON_REQUIRED', 422);
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $comment) {
            if (in_array(self::state($o), self::TERMINAL, true)) {
                throw new ApiException('The problem comment is read-only once an order is closed or cancelled.', 'ORDER_TERMINAL', 409);
            }
            $before = $o->problem_comment;
            $o->forceFill($comment === null ? ['problem_comment' => null, 'problem_at' => null, 'problem_by_staff_id' => null] : ['problem_comment' => trim($comment), 'problem_at' => now(), 'problem_by_staff_id' => $by->id])->save();
            $this->event($o, $comment === null ? 'problem_cleared' : 'problem_flagged', $by, ['before' => $before], $comment);
        });
    }

    /** Delivery to pickup (clears the address and releases the driver) or pickup to delivery (needs an address; the fee is worked out again). */
    public function changeMode(Staff $by, int $orderId, string $mode, ?array $address, ?int $expected = null): Order
    {
        $this->need($by, ['DELIVERY_ORDER_EDIT', 'DELIVERY_ORDER_MANAGE']);
        if (! in_array($mode, ['delivery', 'pickup'], true)) {
            throw new ApiException('Choose delivery or pickup.', 'BAD_MODE', 422);
        }

        return $this->run($orderId, $expected, function (Order $o) use ($by, $mode, $address) {
            $this->terminalGuard($o);
            if (in_array(self::state($o), ['out', 'delivered'], true)) {
                throw new ApiException('The order has already left.', 'BAD_STATE', 409);
            }
            $from = $o->fulfilment === 'delivery' ? 'delivery' : 'pickup';
            if ($from === $mode) {
                return;
            }
            if ($mode === 'pickup') {
                $this->closeAssignment($o, 'changed to pickup');
                $o->items()->where('entry_source', 'delivery_fee')->delete();
                $o->forceFill(['fulfilment' => 'pickup', 'delivery_status' => null, 'courier_staff_id' => null, 'delivery_address' => null, 'delivery_address_id' => null, 'delivery_notes' => null, 'delivery_zone_code' => null,
                    'delivery_fee_cents' => null, 'delivery_fee_json' => null, 'delivery_state' => in_array($o->delivery_state, ['awaiting_dispatch'], true) ? null : $o->delivery_state])->save();
            } else {
                $a = self::cleanAddress($address ?? []);
                if (! $a['street'] && ! $a['landmark']) {
                    throw new ApiException('A delivery needs an address: at least the street or a landmark.', 'ADDRESS_REQUIRED', 422);
                }
                $zone = FeeEngine::resolve($a['district']);
                $aid = DB::table('delivery_addresses')->insertGetId($a + ['customer_id' => $o->delivery_customer_id, 'phone' => $o->customer_phone, 'zone_code' => $zone['code'] ?? null, 'is_default' => false, 'is_active' => true, 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $o->forceFill(['fulfilment' => 'delivery', 'delivery_status' => 'new', 'delivery_address' => mb_substr(self::addressLine($a), 0, 250), 'delivery_address_id' => $aid, 'delivery_notes' => $a['notes'], 'delivery_zone_code' => $zone['code'] ?? null])->save();
                $this->repriceInline($o->refresh(), $by);
            }
            $this->event($o, 'order_type_changed', $by, ['from' => $from, 'to' => $mode]);
        });
    }

    /** Orders that stop a till from closing: out for delivery, or delivered with money or the driver not settled. @return list<array<string, mixed>> */
    public function blockingTillClose(?int $staffId = null): array
    {
        $out = [];
        $q = Order::where('fulfilment', 'delivery')->where(fn ($w) => $w->whereNull('delivery_state')->orWhereNotIn('delivery_state', ['closed', 'cancelled']))->where('status', '!=', 'voided')
            ->where(fn ($w) => $w->where('delivery_status', 'dispatched')->orWhereIn('delivery_state', ['out', 'delivered', 'awaiting_dispatch']));
        if ($staffId) {
            $q->where('waiter_id', $staffId);
        }
        foreach ($q->get() as $o) {
            $state = self::state($o);
            if (in_array($state, ['closed', 'cancelled'], true)) {
                continue;
            }
            $pay = PaymentSummary::for($o, app(TotalsService::class)->forOrder($o));
            $why = $state === 'out' ? 'Out for delivery: the driver has not delivered it' : ($state === 'awaiting_dispatch' ? 'Awaiting dispatch' : (! $o->returned_at ? 'Delivered, but the driver has not returned' : ((float) $pay['balance'] > 0 ? 'Delivered, but not paid' : null)));
            if ($why === null) {
                continue;
            }
            $out[] = ['order_id' => $o->id, 'customer' => $o->tab_name, 'state' => $state, 'label' => self::LABELS[$state], 'reason' => $why, 'balance' => $pay['balance']];
        }

        return $out;
    }
}
