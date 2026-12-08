<?php

namespace App\Services\Payments;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Plugin;
use App\Models\Staff;
use App\Plugins\Contracts\PaymentProvider;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Plugins\PluginManager;
use App\Services\AuditLogger;
use App\Services\Orders\Authorization;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderTables;
use App\Services\Orders\TotalsService;
use App\Support\AuditEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Takes payments through whatever payment plugins are enabled, and closes orders that are settled.
 *
 * The ledger is the `payments` table. A payment is created `pending` inside a transaction that holds the order
 * lock (so a double tap or two devices can never create two), then handed to the plugin outside any lock, then
 * moved to its final state exactly once by applyResult(), whether the answer came back immediately, from a poll
 * or from a webhook. The order closes when succeeded payments cover the total, never before.
 */
class PaymentService
{
    public function __construct(
        private readonly PluginManager $plugins,
        private readonly TotalsService $totals,
        private readonly Authorization $auth,
    ) {}

    // ------------------------------------------------------------------ what can be offered

    /** @return list<array<string, mixed>> */
    public function tenders(): array
    {
        $out = [];
        foreach (Plugin::where('type', 'payment')->where('enabled', true)->orderBy('name')->get() as $row) {
            if (\App\Services\Sync\SyncConfig::blocksPlugin($row->id)) {
                continue;   // the back office defines payment types and this one is not (or no longer) among them
            }
            $t = $this->plugins->guard($row->id, fn (PaymentProvider $p) => $p->tender(), fn () => null);
            $out[] = $t
                ? ['plugin_id' => $row->id, 'name' => $row->name, 'unavailable' => false] + $t
                : ['plugin_id' => $row->id, 'name' => $row->name, 'label' => $row->name, 'unavailable' => true, 'fields' => [], 'async' => false, 'message' => $row->health_message];
        }

        // Payment types the back office defines that need no plugin (card slip, voucher, bank transfer…).
        foreach (\App\Services\Sync\SyncConfig::manualTenders() as $m) {
            $rd = $m['redeem'] ?? null;
            $out[] = ['plugin_id' => 'manual:'.$m['code'], 'name' => $m['name'], 'label' => $m['name'], 'method' => $m['family'], 'async' => false, 'unavailable' => false, 'redeem' => $rd, 'fields' => $rd ? [
                ['key' => 'reference', 'label' => ['voucher' => 'Voucher / ticket number', 'coupon' => 'Coupon number', 'points' => 'Member number or phone'][$rd], 'type' => 'text', 'required' => true, 'placeholder' => 'Type or scan'],
            ] : [
                ['key' => 'reference', 'label' => $m['requires_reference'] ? 'Reference / slip number' : 'Reference (optional)', 'type' => 'text', 'required' => $m['requires_reference'], 'placeholder' => 'Slip, voucher or transfer number'],
            ]];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function summary(Order $order): array
    {
        $order->load(['items', 'discounts']);

        return PaymentSummary::for($order, $this->totals->forOrder($order));
    }

    // ------------------------------------------------------------------ taking a payment

    /**
     * @param  array<string, mixed>  $fields
     * @return array{payment: Payment, created: bool}
     */
    public function start(Order $order, Staff $staff, string $pluginId, ?string $amount, array $fields, ?string $key): array
    {
        if ($key && ($existing = Payment::where('idempotency_key', $key)->first())) {
            return ['payment' => $existing, 'created' => false];   // the retry of a tap that already landed
        }
        if ((int) $order->waiter_id !== (int) $staff->id && ! $staff->hasPermission('F_AOT')) {
            throw new ApiException("You can't take a payment on another server's order.", 'FORBIDDEN', 403);
        }
        $shift = app(\App\Services\Till\TillService::class)->settleShift($staff);   // payments need an open till shift (and the cashier of that shift); ordering does not

        if (str_starts_with($pluginId, 'manual:')) {
            return $this->startManual($order, $staff, substr($pluginId, 7), $amount, $fields, $key);
        }

        $row = Plugin::find($pluginId);
        $row || throw new ApiException('There is no payment method called that.', 'NOT_FOUND', 404);
        $tender = $row ? $this->plugins->guard($pluginId, fn (PaymentProvider $p) => $p->tender(), fn () => null) : null;
        if (! $row || ! $row->enabled || ! $tender) {
            throw new ApiException('That payment method is not available right now.', 'PLUGIN_UNAVAILABLE', 409);
        }
        foreach ($tender['fields'] ?? [] as $f) {
            if (! empty($f['required']) && trim((string) ($fields[$f['key']] ?? '')) === '') {
                throw new ApiException(($f['label'] ?? $f['key']).' is required.', 'FIELD_REQUIRED', 422);
            }
        }
        $currency = (string) config('pos.currency', 'KES');
        if (! empty($tender['currencies']) && ! in_array($currency, $tender['currencies'], true)) {
            throw new ApiException($tender['label'].' does not take '.$currency.'.', 'CURRENCY_NOT_SUPPORTED', 422);
        }

        $payment = DB::transaction(function () use ($order, $staff, $row, $tender, $amount, $fields, $key, $currency, $shift) {
            $o = Order::lockForUpdate()->find($order->id) ?? throw new ApiException('Order not found.', 'NOT_FOUND', 404);
            if (! $o->isLive() || $o->status === 'held') {
                throw new ApiException($o->status === 'held' ? 'This order is on hold. Resume it first.' : 'This order is already closed.', 'ORDER_NOT_PAYABLE', 409);
            }
            if ($o->order_type !== 'quick_service' && OrderItem::where('order_id', $o->id)->where('status', OrderItem::NEW)->where('is_modifier', false)->where('is_comment', false)->exists()) {
                throw new ApiException('Send the new items to the kitchen before taking payment.', 'UNSENT_ITEMS', 409);
            }
            if (Payment::hasPending($o->id)) {
                throw new ApiException('A payment is already waiting for the guest. Finish or cancel it first.', 'PAYMENT_PENDING', 409);
            }

            $s = $this->summary($o);
            $balance = TotalsService::cents($s['balance']);
            if ($balance <= 0) {
                throw new ApiException('There is nothing left to pay on this order.', 'NOTHING_TO_PAY', 409);
            }
            $cents = ($amount === null || $amount === '') ? $balance : TotalsService::cents($amount);
            if ($cents <= 0) {
                throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
            }
            if ($cents > $balance) {
                throw new ApiException('That is more than the balance of '.$s['balance'].'.', 'AMOUNT_EXCEEDS_BALANCE', 422);
            }
            if (! empty($tender['whole_amount']) && $cents % 100 !== 0) {
                throw new ApiException($tender['label'].' takes whole amounts only. Pay a whole amount by it and the rest another way.', 'AMOUNT_NOT_WHOLE', 422);
            }
            if (isset($tender['min_amount']) && $cents < (int) round($tender['min_amount'] * 100)) {
                throw new ApiException($tender['label'].' needs at least '.number_format($tender['min_amount'], 2).'.', 'AMOUNT_TOO_SMALL', 422);
            }
            if (isset($tender['max_amount']) && $cents > (int) round($tender['max_amount'] * 100)) {
                throw new ApiException($tender['label'].' takes at most '.number_format($tender['max_amount'], 2).' at a time.', 'AMOUNT_TOO_LARGE', 422);
            }

            $p = Payment::create([
                'order_id' => $o->id, 'plugin_id' => $row->id, 'method' => $tender['method'], 'tender_label' => $tender['label'],
                'amount' => $cents / 100, 'currency' => $currency, 'status' => Payment::PENDING,
                'merchant_ref' => 'POS'.$o->id.'-'.strtoupper(Str::random(8)), 'idempotency_key' => $key, 'shift_id' => $shift->id,
                'payer' => $this->maskPayer($fields), 'staff_id' => $staff->id, 'message' => 'Starting…',
            ]);
            $this->event($p, 'started', Payment::PENDING, ['amount' => TotalsService::fmt($cents), 'plugin' => $row->id]);
            $o->increment('revision');
            AuditLogger::log(AuditEvents::PAYMENT_STARTED, $o->id, ['payment_id' => $p->id, 'plugin' => $row->id, 'amount' => TotalsService::fmt($cents)], null, $staff->id, [
                'entity_type' => 'payment', 'entity_id' => $p->id,
            ]);

            return $p;
        });

        $request = new PaymentRequest(
            $payment->id, $order->id, number_format((float) $payment->amount, 2, '.', ''), $payment->currency, $payment->merchant_ref,
            'Order '.$order->id, $fields, $this->plugins->webhookUrl($row)
        );
        $result = $this->plugins->guard($pluginId, fn (PaymentProvider $p) => $p->charge($request), fn (string $m) => PaymentResult::failed($m));
        $this->applyResult($payment->id, $result, 'charge', $staff);
        $this->applyEarlyCallback($payment->refresh(), $staff);

        return ['payment' => $payment->refresh(), 'created' => true];
    }

    /** A callback that arrived before the payment's reference was saved is applied now. */
    private function applyEarlyCallback(Payment $payment, ?Staff $staff): void
    {
        if ($payment->status !== Payment::PENDING || ! $payment->reference) {
            return;
        }
        $key = 'early-callback:'.$payment->plugin_id.':'.$payment->reference;
        $early = \Illuminate\Support\Facades\Cache::pull($key);
        if (! is_array($early)) {
            return;
        }
        $claimed = $early['meta']['callback_amount'] ?? null;
        if ($early['status'] === PaymentResult::SUCCEEDED && $claimed !== null && abs((float) $claimed - (float) $payment->amount) >= 0.005) {
            return;   // the amount does not match what we asked for: it is checked with the provider like any other doubtful callback
        }
        $r = match ($early['status']) {
            PaymentResult::SUCCEEDED => PaymentResult::succeeded($payment->reference, (string) $early['message'], (array) $early['meta'], $early['receipt'] ?? null),
            PaymentResult::FAILED => PaymentResult::failed((string) $early['message'], $payment->reference, (array) $early['meta']),
            default => null,
        };
        $r && $this->applyResult($payment->id, $r, 'webhook', $staff);
    }

    /**
     * A back-office payment type with no plugin: the cashier has taken the money another way and records it. It succeeds at once, with an
     * optional (or required) reference, and the order closes when covered. Refunds of it are recorded manually like any non-refunding method.
     *
     * @param  array<string, mixed>  $fields
     * @return array{payment: Payment, created: bool}
     */
    private function startManual(Order $order, Staff $staff, string $code, ?string $amount, array $fields, ?string $key): array
    {
        $t = collect(\App\Services\Sync\SyncConfig::manualTenders())->firstWhere('code', $code) ?? throw new ApiException('That payment method is not available right now.', 'PLUGIN_UNAVAILABLE', 409);
        $ref = trim((string) ($fields['reference'] ?? ''));
        $redeem = $t['redeem'] ?? null;
        if (($t['requires_reference'] || $redeem) && $ref === '') {
            throw new ApiException('Reference / slip number is required.', 'FIELD_REQUIRED', 422);
        }
        $ledger = app(LedgerPayments::class);
        $spent = null;
        $redeemer = app(RedeemTenders::class);
        $key = $key ?: ($redeem ? 'auto-'.uniqid('', true) : null);
        try {
        $payment = DB::transaction(function () use ($order, $staff, $t, $code, $amount, $ref, $key, $ledger, $redeem, $redeemer, &$spent) {
            $o = Order::lockForUpdate()->find($order->id) ?? throw new ApiException('Order not found.', 'NOT_FOUND', 404);
            $balance = $ledger->payable($o, $staff);
            $cents = ($amount === null || $amount === '') ? $balance : TotalsService::cents($amount);
            if ($cents <= 0) {
                throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
            }
            if ($cents > $balance) {
                throw new ApiException('That is more than the balance of '.TotalsService::fmt($balance).'.', 'AMOUNT_EXCEEDS_BALANCE', 422);
            }
            $meta = ['code' => $code];
            $label = $t['name'];
            if ($redeem) {
                // The value comes from where it lives, never from what the cashier types: take what the bill can use, capped by any smaller amount asked for.
                $spent = $redeemer->quote($redeem, $ref, $cents);
                $cents = min($cents, (int) $spent['cents']);
                if ($cents <= 0) {
                    throw new ApiException('That has no value left to use.', 'NOTHING_TO_REDEEM', 422);
                }
                $spent['cents'] = $cents;
                $redeemer->spend($spent, $ref, 'POS'.$o->id, (string) $key);
                $meta += $spent['meta'];
                $label = $t['name'].' '.$ref;
            }
            $p = $ledger->record($o, $staff, 'manual', $t['family'], $label, $cents, $meta, $ref !== '' ? mb_substr($ref, 0, 100) : null, $key);
            $this->settle($o->refresh(), $staff);

            return $p;
        });
        } catch (\Throwable $e) {
            if ($spent) {
                $redeemer->unspend($spent, (string) $key);
            }
            throw $e;
        }

        return ['payment' => $payment->refresh(), 'created' => true];
    }

    // ------------------------------------------------------------------ outcomes

    /**
     * Moves a payment to its state, once. Safe to call again with the same answer (a repeated webhook, a poll
     * racing a webhook). A success that arrives after the payment was cancelled is recorded as a late success
     * for someone to review, because the guest's money has moved.
     */
    public function applyResult(int $paymentId, PaymentResult $r, string $source, ?Staff $staff = null): Payment
    {
        $closedNow = false;
        $p = DB::transaction(function () use ($paymentId, $r, $source, $staff, &$closedNow) {
            $p = Payment::lockForUpdate()->findOrFail($paymentId);
            $order = Order::lockForUpdate()->find($p->order_id);
            $meta = array_merge($p->meta ?? [], $r->meta);

            if ($r->status === PaymentResult::PENDING) {
                if ($p->status === Payment::PENDING) {
                    $r->action && $meta['action'] = $r->action;
                    $p->update(['reference' => $r->reference ?: $p->reference, 'message' => mb_substr($r->message, 0, 250), 'meta' => $meta]);
                    $this->event($p, $source, Payment::PENDING, ['message' => $r->message]);
                }

                return $p;
            }

            if ($r->status === PaymentResult::SUCCEEDED) {
                if ($p->status === Payment::SUCCEEDED) {
                    $this->event($p, $source.'_duplicate', Payment::SUCCEEDED, []);

                    return $p;
                }
                $late = $p->status !== Payment::PENDING;
                unset($meta['action'], $meta['qr_image']);
                // A callback or background check has no signed-in person: the one who started the payment is the one who closes the sale.
                $staff ??= $p->staff_id ? Staff::find($p->staff_id) : null;
                // A guest who paid less than asked (a paybill payment): the payment counts for what actually arrived.
                if (isset($meta['settled_amount']) && (float) $meta['settled_amount'] > 0 && (float) $meta['settled_amount'] < (float) $p->amount) {
                    $p->amount = round((float) $meta['settled_amount'], 2);
                }
                $p->update([
                    'status' => Payment::SUCCEEDED, 'reference' => $r->reference ?: $p->reference, 'receipt' => $r->receipt ?: ($meta['receipt'] ?? $p->receipt),
                    'message' => mb_substr($late ? 'Paid after it was cancelled. Needs review.' : $r->message, 0, 250), 'meta' => $meta,
                    'tendered' => isset($meta['tendered']) ? $meta['tendered'] : $p->tendered,
                    'change_given' => isset($meta['change']) ? $meta['change'] : $p->change_given, 'completed_at' => now(),
                    'shift_id' => $p->shift_id ?: ($p->staff_id ? app(\App\Services\Till\TillService::class)->current($p->staff_id)?->id : null),
                ]);
                $this->event($p, $late ? 'late_success' : $source, Payment::SUCCEEDED, ['message' => $r->message]);
                AuditLogger::log($late ? AuditEvents::PAYMENT_LATE_SUCCESS : AuditEvents::PAYMENT_SUCCEEDED, $p->order_id,
                    ['payment_id' => $p->id, 'plugin' => $p->plugin_id, 'amount' => number_format((float) $p->amount, 2, '.', ''), 'source' => $source], null, $staff?->id,
                    ['entity_type' => 'payment', 'entity_id' => $p->id]);
                if ($order) {
                    $order->increment('revision');
                    $closedNow = $this->settle($order->refresh(), $staff);
                }

                return $p->refresh();
            }

            // failed
            if ($p->status === Payment::PENDING) {
                $p->update(['status' => Payment::FAILED, 'message' => mb_substr($r->message, 0, 250), 'meta' => array_diff_key($meta, ['qr_image' => 1]), 'completed_at' => now(),
                    'reference' => $r->reference ?: $p->reference]);
                $this->event($p, $source, Payment::FAILED, ['message' => $r->message]);
                AuditLogger::log(AuditEvents::PAYMENT_FAILED, $p->order_id, ['payment_id' => $p->id, 'plugin' => $p->plugin_id, 'reason' => mb_substr($r->message, 0, 200)],
                    null, $staff?->id, ['entity_type' => 'payment', 'entity_id' => $p->id]);
                $order?->increment('revision');
            }

            return $p;
        });
        $p->setAttribute('closed_order', $closedNow);

        return $p;
    }

    /** Closes the order when succeeded payments cover it. Returns whether it closed. Call inside a transaction holding the order lock. */
    public function settle(Order $order, ?Staff $staff): bool
    {
        if (! $order->isLive() || $order->status === 'held') {
            return false;
        }
        $order->load(['items', 'discounts']);
        $t = $this->totals->forOrder($order);
        $hasItems = $order->items->where('is_modifier', false)->where('is_comment', false)->isNotEmpty();
        $paid = Payment::paidCents($order->id);
        if (! $hasItems || $paid < TotalsService::cents($t['total'])) {
            return false;
        }

        // A counter sale has no separate Send step: sending it now keeps the kitchen ticket and the stock write-off true.
        if ($order->order_type === 'quick_service' && $staff) {
            try {
                app(OrderService::class)->fire($order->loadMissing(['table:id,label', 'waiter:id,name']), $staff);
            } catch (ApiException $e) {
                if ($e->errorCode !== 'NOTHING_TO_SEND') {
                    throw $e;
                }
            }
        }

        $previous = $order->status;
        $order->update(['status' => 'closed', 'closed_at' => now(), 'active_table_id' => null, 'close_reason' => 'Paid', 'closed_by_staff_id' => $staff?->id]);
        OrderTables::release($order);
        $order->increment('revision');
        $this->afterClose($order, $staff);
        app(\App\Services\Service\ReservationService::class)->orderClosed($order);
        AuditLogger::log(AuditEvents::ORDER_CLOSED, $order->id, ['previous_status' => $previous, 'total' => $t['total'], 'paid' => TotalsService::fmt($paid), 'settled_by_payment' => true],
            null, $staff?->id, ['entity_type' => 'order', 'entity_id' => $order->id, 'before' => ['status' => $previous], 'after' => ['status' => 'closed', 'total' => $t['total']]]);

        return true;
    }

    /** Receipt and fiscal reporting for a sale that just closed. Neither can ever stop the sale: failures become queue rows. */
    private function afterClose(Order $order, ?Staff $staff): void
    {
        try {
            $devices = app(\App\Services\Devices\DeviceService::class);
            $devices->forRole('receipt_printer') && app(\App\Services\Devices\PrintService::class)->queueReceipt($order, $staff?->id);
            Payment::where('order_id', $order->id)->where('status', Payment::SUCCEEDED)->where('method', 'cash')->exists() && $devices->openDrawer($staff?->id, $order->id, 'sale');
            app(\App\Services\Fiscal\FiscalService::class)->enqueue($order);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ------------------------------------------------------------------ status, cancel, callbacks

    /** Asks the plugin about a pending payment (at most every few seconds) and applies the answer. */
    public function refresh(Payment $payment, ?Staff $staff = null, bool $force = false): Payment
    {
        if ($payment->status !== Payment::PENDING) {
            return $payment;
        }
        $min = (int) config('pos.payments.poll_min_seconds', 3);
        if (! $force && $payment->last_polled_at && $payment->last_polled_at->gt(now()->subSeconds($min))) {
            return $payment;
        }
        $payment->update(['last_polled_at' => now()]);
        $row = Plugin::find($payment->plugin_id);
        if (! $row) {
            return $payment;
        }
        $result = $this->plugins->guardRow($row, fn (PaymentProvider $p) => $p->status($payment), fn (string $m) => PaymentResult::pending($payment->reference, $m));

        return $this->applyResult($payment->id, $result, 'poll', $staff)->refresh();
    }

    /** The cashier types a code the guest shows (M-Pesa paybill/till). Only plugins that can claim a code accept it. */
    public function attachCode(Payment $payment, string $code, ?Staff $staff = null): Payment
    {
        if ($payment->status !== Payment::PENDING) {
            return $payment;
        }
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > 40) {
            throw new ApiException('Enter the code from the guest\'s M-Pesa message.', 'BAD_VALUE', 422);
        }
        $row = Plugin::find($payment->plugin_id) ?? throw new ApiException('That payment method is not available right now.', 'PLUGIN_UNAVAILABLE', 409);
        if (! $this->plugins->guardRow($row, fn (PaymentProvider $p) => method_exists($p, 'claimCode'), fn () => true)) {
            throw new ApiException('This payment method does not take a code.', 'NOT_SUPPORTED', 422);   // raised here: guardRow turns a provider's own exception into a message
        }
        $result = $this->plugins->guardRow($row, function (PaymentProvider $p) use ($payment, $code) {
            return $p->claimCode($payment, $code);
        }, fn (string $m) => PaymentResult::pending($payment->reference, $m));
        $this->event($payment, 'code_entered', null, ['by' => $staff?->id]);

        return $this->applyResult($payment->id, $result, 'code', $staff)->refresh();
    }

    /**
     * Stops waiting for the guest. A mobile prompt cannot be recalled, so if the guest still approves, the money is
     * recorded as a late success for review rather than lost. The cashier who started it may cancel after a short
     * wait; sooner, or for someone else's payment, needs PAYMENT_CANCEL (or a PIN from someone who holds it).
     */
    public function cancel(Payment $payment, Staff $staff, ?string $pin): Payment
    {
        $waited = $payment->created_at && $payment->created_at->lte(now()->subSeconds((int) config('pos.payments.cancel_after_seconds', 60)));
        $own = (int) $payment->staff_id === (int) $staff->id;
        $authBy = ($own && $waited) ? null : $this->auth->require($staff, ['PAYMENT_CANCEL'], $pin, 'cancel a payment');

        return DB::transaction(function () use ($payment, $staff, $authBy) {
            $p = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($p->status !== Payment::PENDING) {
                throw new ApiException('That payment already finished ('.$p->status.').', 'PAYMENT_FINISHED', 409);
            }
            $p->update(['status' => Payment::CANCELLED, 'message' => 'Cancelled by '.$staff->name.'.', 'completed_at' => now()]);
            $this->event($p, 'cancelled', Payment::CANCELLED, ['by' => $staff->id]);
            Order::where('id', $p->order_id)->increment('revision');
            AuditLogger::log(AuditEvents::PAYMENT_CANCELLED, $p->order_id, ['payment_id' => $p->id, 'plugin' => $p->plugin_id], $authBy?->id, $staff->id,
                ['entity_type' => 'payment', 'entity_id' => $p->id]);

            return $p;
        });
    }

    /** A provider callback. Returns whether it was understood; the HTTP answer is always 200 so providers do not retry forever. */
    public function webhook(string $pluginId, string $token, Request $request): bool
    {
        $row = Plugin::find($pluginId);
        $expected = $row ? (string) ($row->config()['webhook_token'] ?? '') : '';
        if (! $row || $expected === '' || ! hash_equals($expected, $token)) {
            return false;
        }
        $event = $this->plugins->guardRow($row, fn (PaymentProvider $p) => $p->webhook($request), fn () => null);
        if (! $event) {
            return false;
        }
        $payment = Payment::where('plugin_id', $pluginId)->where(fn ($q) => $q->where('reference', $event->reference)->orWhere('merchant_ref', $event->reference))->first();
        if (! $payment) {
            // The provider can call back before we have saved its reference (the answer to our request is still on its way to us). Keep it for a moment.
            if ($event->result) {
                \Illuminate\Support\Facades\Cache::put('early-callback:'.$pluginId.':'.$event->reference, ['status' => $event->result->status, 'message' => $event->result->message, 'receipt' => $event->result->receipt, 'meta' => $event->result->meta], 600);
            }
            report(new \RuntimeException("Callback for unknown payment reference {$event->reference} on plugin $pluginId."));

            return false;
        }
        $this->event($payment, 'webhook', null, ['body' => mb_substr($request->getContent(), 0, 2000)]);
        $result = $event->result ?? $this->plugins->guardRow($row, fn (PaymentProvider $p) => $p->status($payment), fn (string $m) => PaymentResult::pending($payment->reference, $m));
        $this->applyResult($payment->id, $result, 'webhook');

        return true;
    }

    /** For payments:reconcile: ask the plugin about everything pending for a while. @return array{checked: int, settled: int} */
    public function reconcile(): array
    {
        $stale = Payment::where('status', Payment::PENDING)
            ->where('created_at', '<', now()->subMinutes((int) config('pos.payments.reconcile_after_minutes', 2)))->get();
        $settled = 0;
        foreach ($stale as $p) {
            $after = $this->refresh($p, null, true);
            $after->status !== Payment::PENDING && $settled++;
        }

        return ['checked' => $stale->count(), 'settled' => $settled];
    }

    // ------------------------------------------------------------------ helpers

    private function event(Payment $p, string $type, ?string $after, array $detail): void
    {
        PaymentEvent::create(['payment_id' => $p->id, 'type' => $type, 'status_after' => $after, 'detail' => $detail ?: null]);
    }

    /** Only the last digits of a phone number are kept on our side. */
    private function maskPayer(array $fields): ?string
    {
        $phone = preg_replace('/\D+/', '', (string) ($fields['phone'] ?? ''));

        return $phone !== '' ? '••• '.substr($phone, -4) : null;
    }
}
