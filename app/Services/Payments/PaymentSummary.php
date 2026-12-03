<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\Orders\TotalsService;

/** What has been paid on an order and what is left. Plain queries only, so the order presenter can use it. */
final class PaymentSummary
{
    /**
     * @param  array<string, mixed>  $totals  TotalsService output for the same order
     * @return array{total: string, paid: string, balance: string, overpaid: string, pending: bool, currency: string, payments: list<array<string, mixed>>}
     */
    public static function for(Order $order, array $totals): array
    {
        $payments = Payment::where('order_id', $order->id)->orderByDesc('id')->get();
        $total = TotalsService::cents($totals['total']);
        $paid = (int) round($payments->where('status', Payment::SUCCEEDED)->sum('amount') * 100);

        return [
            'total' => TotalsService::fmt($total),
            'paid' => TotalsService::fmt($paid),
            'balance' => TotalsService::fmt(max(0, $total - $paid)),
            'overpaid' => TotalsService::fmt(max(0, $paid - $total)),
            'pending' => $payments->contains('status', Payment::PENDING),
            'currency' => (string) config('pos.currency', 'KES'),
            'payments' => $payments->map(fn (Payment $p) => self::row($p))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function row(Payment $p): array
    {
        return [
            'id' => $p->id, 'plugin_id' => $p->plugin_id, 'method' => $p->method, 'label' => $p->tender_label,
            'amount' => number_format((float) $p->amount, 2, '.', ''), 'status' => $p->status, 'message' => $p->message,
            'payer' => $p->payer, 'receipt' => $p->receipt, 'reference' => $p->reference,
            'tendered' => $p->tendered !== null ? number_format((float) $p->tendered, 2, '.', '') : null,
            'change' => $p->change_given !== null ? number_format((float) $p->change_given, 2, '.', '') : null,
            'action' => $p->status === Payment::PENDING ? ($p->meta['action'] ?? null) : null,
            'qr' => $p->status === Payment::PENDING && ! empty($p->meta['qr_image']) ? 'data:image/png;base64,'.$p->meta['qr_image'] : null,
            'refunded' => TotalsService::fmt(Refund::refundedCents($p->id)),
            'refundable' => TotalsService::fmt($p->status === Payment::SUCCEEDED ? max(0, TotalsService::cents($p->amount) - Refund::refundedCents($p->id)) : 0),
            'created_at' => $p->created_at?->toIso8601String(), 'completed_at' => $p->completed_at?->toIso8601String(),
        ];
    }
}
