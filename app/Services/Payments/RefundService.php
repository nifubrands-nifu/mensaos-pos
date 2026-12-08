<?php

namespace App\Services\Payments;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plugin;
use App\Models\Refund;
use App\Models\Staff;
use App\Plugins\Contracts\PaymentProvider;
use App\Plugins\Contracts\SupportsRefunds;
use App\Plugins\Payments\PaymentResult;
use App\Plugins\PluginManager;
use App\Services\AuditLogger;
use App\Services\Orders\Authorization;
use App\Services\Orders\TotalsService;
use App\Services\Till\TillService;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * Money back to the guest, against a payment on a closed sale. Needs REFUND (or a PIN from someone who holds it).
 * Cash is refunded by the cashier and leaves the till. A plugin that implements SupportsRefunds sends the money
 * back itself. Any other method can only be recorded as "refunded manually", which says so in the ledger and audit log.
 * Refunds never reopen an order.
 */
class RefundService
{
    public function __construct(private readonly Authorization $auth, private readonly PluginManager $plugins, private readonly TillService $till) {}

    public function refund(Staff $staff, Payment $payment, string $amount, string $reason, bool $manual, ?string $pin, ?string $key, ?Staff $confirmedBy = null): array
    {
        if ($key && ($dup = Refund::where('idempotency_key', $key)->first())) {
            return ['refund' => $dup, 'created' => false];
        }
        if (in_array($payment->method, ['deposit', 'credit', 'house'], true)) {
            throw new ApiException($payment->method === 'deposit'
                ? 'This was paid from an advance deposit. Refund the booking deposit instead.'
                : ($payment->method === 'house' ? 'This was settled to a house account. Correct it on the account, not as a refund.' : 'This was put on a company account. Correct it on the account, not as a refund.'), 'REFUND_NOT_SUPPORTED', 422);
        }
        // A closed-order deletion/return is already authorised (F_DCO or a confirmed F_STRN/F_REP/F_DP); a plain refund needs REFUND.
        $by = $confirmedBy ?: $this->auth->require($staff, ['REFUND'], $pin, 'refund a sale');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new ApiException('A reason is required.', 'REASON_REQUIRED', 422);
        }

        // A voucher or coupon is not money: refunding its payment cancels the value. Nothing is paid back, the voucher cannot be spent again
        // (the Back Office voids it) and the coupon number stays used.
        $stored = (string) (((array) $payment->meta)['redeem'] ?? '');
        if (in_array($stored, ['voucher', 'coupon'], true)) {
            $manual = true;
            $reason = trim($reason) !== '' ? $reason : 'Value cancelled';
            if ($stored === 'voucher') {
                app(\App\Services\Sync\BoTickets::class)->voidVoucher((string) ($payment->meta['code'] ?? $payment->reference), 'POS refund of payment '.$payment->id);   // refuses the refund if the Back Office cannot be reached
            }
        }

        $row = Plugin::find($payment->plugin_id);
        $provider = $row ? $this->plugins->guardRow($row, fn (PaymentProvider $p) => $p instanceof SupportsRefunds, fn () => false) : false;
        if (! $provider && ! $manual) {
            throw new ApiException(($payment->tender_label ?: 'This method').' cannot refund by itself. Pay the guest back outside the POS, then record it as refunded manually.', 'REFUND_NOT_SUPPORTED', 422);
        }
        $auto = $provider && ! $manual;

        $refund = DB::transaction(function () use ($staff, $payment, $amount, $reason, $manual, $by, $key, $auto, $stored) {
            $p = Payment::lockForUpdate()->findOrFail($payment->id);
            $order = Order::findOrFail($p->order_id);
            if ($p->status !== Payment::SUCCEEDED) {
                throw new ApiException('Only a payment that went through can be refunded.', 'NOT_REFUNDABLE', 409);
            }
            if ($order->isLive()) {
                throw new ApiException('Refunds are for closed sales. Take the item off the order instead.', 'ORDER_STILL_OPEN', 409);
            }
            $cents = TotalsService::cents($amount);
            $left = TotalsService::cents($p->amount) - Refund::refundedCents($p->id);
            if ($cents <= 0) {
                throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
            }
            if ($cents > $left) {
                throw new ApiException('Only '.TotalsService::fmt($left).' of this payment is left to refund.', 'AMOUNT_EXCEEDS_REFUNDABLE', 422);
            }

            return Refund::create([
                'payment_id' => $p->id, 'order_id' => $p->order_id, 'plugin_id' => $p->plugin_id, 'method' => $p->method, 'amount' => $cents / 100,
                'reason' => mb_substr($reason, 0, 250), 'status' => $auto ? 'pending' : 'succeeded', 'manual' => ! $auto,
                'message' => $auto ? 'Sending…' : (in_array($stored, ['voucher', 'coupon'], true) ? 'The '.$stored.' value is cancelled. Nothing is paid back.' : 'Recorded as refunded outside the POS.'), 'staff_id' => $staff->id, 'authorized_by_id' => $by?->id,
                'shift_id' => $this->till->ensure($staff->id)->id, 'idempotency_key' => $key,
            ]);
        });

        if ($auto) {
            $fmt = TotalsService::fmt(TotalsService::cents($refund->amount));
            $result = $this->plugins->guardRow(Plugin::findOrFail($payment->plugin_id), fn (SupportsRefunds $p) => $p->refund($payment, $fmt, $reason), fn (string $m) => PaymentResult::failed($m));
            $ok = $result->status === PaymentResult::SUCCEEDED;
            $refund->update(['status' => $ok ? 'succeeded' : 'failed', 'reference' => $result->reference, 'message' => mb_substr($result->message, 0, 250)]);
        }

        $refund->refresh();
        AuditLogger::log($refund->status === 'succeeded' ? AuditEvents::REFUND_ISSUED : AuditEvents::REFUND_FAILED, $refund->order_id, [
            'refund_id' => $refund->id, 'payment_id' => $refund->payment_id, 'plugin' => $refund->plugin_id, 'amount' => number_format((float) $refund->amount, 2, '.', ''),
            'manual' => $refund->manual, 'reason' => $refund->reason,
        ], $by?->id, $staff->id, ['entity_type' => 'refund', 'entity_id' => $refund->id]);

        if ($refund->status === 'succeeded' && $refund->method === 'cash') {
            try {
                app(\App\Services\Devices\DeviceService::class)->openDrawer($staff->id, $refund->order_id, 'refund');   // paying cash back needs the drawer
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($refund->status === 'succeeded') {
            // Tax authority first (a credit note for every refund), then the paper. Neither may undo a refund that already happened.
            try {
                app(\App\Services\Fiscal\FiscalService::class)->enqueueCreditNote($refund);
            } catch (\Throwable $e) {
                report($e);
            }
            if (! $confirmedBy) {   // a closed-order delete/return prints one receipt for all its refunds
                try {
                    app(\App\Services\Devices\PrintService::class)->queueReturnReceipt(Order::findOrFail($refund->order_id), [$refund->id], $staff->id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return ['refund' => $refund, 'created' => true];
    }

    /** @return array<string, mixed> */
    public static function row(Refund $r): array
    {
        return [
            'id' => $r->id, 'payment_id' => $r->payment_id, 'order_id' => $r->order_id, 'plugin_id' => $r->plugin_id, 'method' => $r->method,
            'amount' => number_format((float) $r->amount, 2, '.', ''), 'reason' => $r->reason, 'status' => $r->status, 'manual' => $r->manual,
            'message' => $r->message, 'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
