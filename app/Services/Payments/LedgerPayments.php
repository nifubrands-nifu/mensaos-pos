<?php

namespace App\Services\Payments;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Orders\TotalsService;
use App\Support\AuditEvents;
use Illuminate\Support\Str;

/**
 * Payments that settle part of a bill from money (or credit) that already exists elsewhere: an advance deposit held
 * on a booking, or a company credit account. They are ordinary succeeded rows in `payments`, so totals, closing,
 * receipts and the audit trail treat them like any other tender. Call inside a transaction holding the order lock.
 */
final class LedgerPayments
{
    public function __construct(private readonly PaymentService $payments) {}

    /** The most that can still be settled on this order, in cents. Throws when the order cannot take a payment now. */
    public function payable(Order $o, Staff $staff): int
    {
        app(\App\Services\Till\TillService::class)->settleShift($staff);   // no payment of any kind without an open shift, and only by the cashier
        if ((int) $o->waiter_id !== (int) $staff->id && ! $staff->hasPermission('F_AOT')) {
            throw new ApiException("You can't take a payment on another server's order.", 'FORBIDDEN', 403);
        }
        if (! $o->isLive() || $o->status === 'held') {
            throw new ApiException($o->status === 'held' ? 'This order is on hold. Resume it first.' : 'This order is already closed.', 'ORDER_NOT_PAYABLE', 409);
        }
        if ($o->order_type !== 'quick_service' && OrderItem::where('order_id', $o->id)->where('status', OrderItem::NEW)->where('is_modifier', false)->where('is_comment', false)->exists()) {
            throw new ApiException('Send the new items to the kitchen before taking payment.', 'UNSENT_ITEMS', 409);
        }
        if (Payment::hasPending($o->id)) {
            throw new ApiException('A payment is already waiting for the guest. Finish or cancel it first.', 'PAYMENT_PENDING', 409);
        }
        $balance = TotalsService::cents($this->payments->summary($o)['balance']);
        if ($balance <= 0) {
            throw new ApiException('There is nothing left to pay on this order.', 'NOTHING_TO_PAY', 409);
        }

        return $balance;
    }

    /** @param array<string, mixed> $meta */
    public function record(Order $o, Staff $staff, string $pluginId, string $method, string $label, int $cents, array $meta = [], ?string $reference = null, ?string $key = null): Payment
    {
        $p = Payment::create([
            'order_id' => $o->id, 'plugin_id' => $pluginId, 'method' => $method, 'tender_label' => mb_substr($label, 0, 80),
            'amount' => $cents / 100, 'currency' => (string) config('pos.currency', 'KES'), 'status' => Payment::SUCCEEDED,
            'merchant_ref' => 'POS'.$o->id.'-'.strtoupper(Str::random(8)), 'staff_id' => $staff->id, 'message' => mb_substr($label, 0, 250),
            'meta' => $meta ?: null, 'reference' => $reference, 'idempotency_key' => $key, 'completed_at' => now(), 'shift_id' => app(\App\Services\Till\TillService::class)->settleShift($staff)->id,
        ]);
        PaymentEvent::create(['payment_id' => $p->id, 'type' => $pluginId, 'status_after' => Payment::SUCCEEDED, 'detail' => ['amount' => TotalsService::fmt($cents)] + $meta]);
        AuditLogger::log(AuditEvents::PAYMENT_SUCCEEDED, $o->id, ['payment_id' => $p->id, 'plugin' => $pluginId, 'amount' => TotalsService::fmt($cents), 'source' => $pluginId], null, $staff->id,
            ['entity_type' => 'payment', 'entity_id' => $p->id]);
        $o->increment('revision');

        return $p;
    }

    /**
     * Money a guest paid on a website. It belongs to no cashier and no till shift (a guest cannot open one), so it never appears in a drawer count;
     * it is recorded against the order, which then settles like any other. Returns null when nothing is left to pay.
     */
    public function recordOnline(Order $o, Staff $by, string $family, string $label, ?string $reference, string $key): ?Payment
    {
        $cents = TotalsService::cents($this->payments->summary($o)['balance']);
        if ($cents <= 0 || ! $o->isLive() || Payment::where('order_id', $o->id)->where('idempotency_key', $key)->exists()) {
            return null;
        }
        $p = Payment::create([
            'order_id' => $o->id, 'plugin_id' => 'online', 'method' => $family, 'tender_label' => mb_substr($label, 0, 80), 'amount' => $cents / 100,
            'currency' => (string) config('pos.currency', 'KES'), 'status' => Payment::SUCCEEDED, 'merchant_ref' => 'WEB'.$o->id.'-'.strtoupper(Str::random(8)),
            'staff_id' => $by->id, 'message' => mb_substr($label, 0, 250), 'meta' => ['online_ref' => $o->online_ref], 'reference' => $reference, 'idempotency_key' => $key,
            'completed_at' => now(), 'shift_id' => null,
        ]);
        PaymentEvent::create(['payment_id' => $p->id, 'type' => 'online', 'status_after' => Payment::SUCCEEDED, 'detail' => ['amount' => TotalsService::fmt($cents), 'online_ref' => $o->online_ref]]);
        AuditLogger::log(AuditEvents::PAYMENT_SUCCEEDED, $o->id, ['payment_id' => $p->id, 'plugin' => 'online', 'amount' => TotalsService::fmt($cents), 'source' => 'website'], null, $by->id,
            ['entity_type' => 'payment', 'entity_id' => $p->id]);
        $o->increment('revision');

        return $p;
    }
}
