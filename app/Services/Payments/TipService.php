<?php

namespace App\Services\Payments;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Staff;
use App\Models\Tip;
use App\Services\AuditLogger;
use App\Services\Orders\TotalsService;
use Illuminate\Support\Facades\DB;

/**
 * Records a tip or a charitable contribution against one succeeded payment of an order. It is money handed over on top of the bill:
 * it is not added to the order total, revenue or the drawer's expected cash. It can be cancelled with a reason (never edited or deleted).
 */
class TipService
{
    public static function enabled(): bool
    {
        return (bool) config('pos.tips.enabled', true);
    }

    public function record(Staff $by, Order $order, int $paymentId, string $kind, string $amount, ?string $key = null): Tip
    {
        if (! self::enabled()) {
            throw new ApiException('Tips are switched off in this store.', 'TIPS_OFF', 403);
        }
        if (! isset(Tip::KINDS[$kind])) {
            throw new ApiException('Choose tip or charitable contribution.', 'BAD_VALUE', 422, ['field' => 'kind']);
        }
        if ($order->status === 'voided') {
            throw new ApiException('A voided order cannot take a tip.', 'ORDER_VOIDED', 409);
        }
        if (! preg_match('/^\d{1,7}(\.\d{1,2})?$/', $amount) || TotalsService::cents($amount) <= 0) {
            throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422, ['field' => 'amount']);
        }
        $cents = TotalsService::cents($amount);
        $max = (int) config('pos.tips.max_percent_of_bill', 100);

        return DB::transaction(function () use ($by, $order, $paymentId, $kind, $cents, $key, $max) {
            if ($key && ($dup = Tip::where('idempotency_key', $key)->first())) {
                return $dup;
            }
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $p = Payment::where('id', $paymentId)->where('order_id', $order->id)->where('status', Payment::SUCCEEDED)->first();
            if (! $p) {
                throw new ApiException('Choose a payment that was taken on this order.', 'BAD_VALUE', 422, ['field' => 'payment_id']);
            }
            $already = (int) round(((float) Tip::live()->where('order_id', $order->id)->sum('amount')) * 100);
            $billCents = Payment::paidCents($order->id);
            if ($max > 0 && $billCents > 0 && $already + $cents > intdiv($billCents * $max, 100)) {
                throw new ApiException('That is more than '.$max.'% of what the guest paid. Check the amount.', 'TIP_TOO_LARGE', 422, ['field' => 'amount']);
            }
            $tip = Tip::create([
                'order_id' => $order->id, 'payment_id' => $p->id, 'kind' => $kind, 'method' => $p->method, 'tender_label' => $p->tender_label,
                'amount' => $cents / 100, 'currency' => $p->currency, 'shift_id' => $p->shift_id, 'waiter_id' => $order->waiter_id, 'staff_id' => $by->id, 'idempotency_key' => $key,
            ]);
            AuditLogger::log('tip_recorded', $order->id, ['tip_id' => $tip->id, 'kind' => $kind, 'amount' => TotalsService::fmt($cents), 'payment_id' => $p->id], null, $by->id, ['entity_type' => 'tip', 'entity_id' => $tip->id]);

            return $tip;
        });
    }

    public function cancel(Staff $by, Tip $tip, string $reason): Tip
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new ApiException('Say why it is being cancelled.', 'REASON_REQUIRED', 422, ['field' => 'reason']);
        }
        if ($tip->voided_at) {
            throw new ApiException('That tip is already cancelled.', 'ALREADY_CANCELLED', 409);
        }
        $tip->update(['voided_at' => now(), 'voided_reason' => mb_substr($reason, 0, 200), 'voided_by_id' => $by->id]);
        AuditLogger::log('tip_cancelled', $tip->order_id, ['tip_id' => $tip->id, 'amount' => TotalsService::fmt(TotalsService::cents($tip->amount))], null, $by->id, ['entity_type' => 'tip', 'entity_id' => $tip->id, 'reason' => $reason]);

        return $tip;
    }

    /** @return array<int, array<string, mixed>> */
    public function forOrder(Order $order): array
    {
        return Tip::where('order_id', $order->id)->orderBy('id')->get()->map(fn (Tip $t) => [
            'id' => $t->id, 'kind' => $t->kind, 'kind_label' => Tip::KINDS[$t->kind] ?? $t->kind, 'method' => $t->tender_label, 'payment_id' => $t->payment_id,
            'amount' => TotalsService::fmt(TotalsService::cents($t->amount)), 'cancelled' => $t->voided_at !== null, 'reason' => $t->voided_reason,
        ])->all();
    }
}
