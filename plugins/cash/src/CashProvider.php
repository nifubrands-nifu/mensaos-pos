<?php

namespace Plugins\Cash;

use App\Models\Payment;
use App\Plugins\AbstractPaymentProvider;
use App\Plugins\Contracts\SupportsRefunds;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;

/** Cash is confirmed by the cashier, so it succeeds at once. */
class CashProvider extends AbstractPaymentProvider implements SupportsRefunds
{
    public function tender(): array
    {
        return [
            'label' => 'Cash', 'method' => 'cash', 'async' => false, 'change' => true,
            'fields' => [
                ['key' => 'tendered', 'label' => 'Cash received', 'type' => 'number', 'required' => false, 'placeholder' => 'Leave empty for the exact amount'],
            ],
        ];
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $amount = (int) round(((float) $request->amount) * 100);
        $raw = $request->field('tendered');
        $given = ($raw === null || trim((string) $raw) === '') ? $amount : (int) round(((float) $raw) * 100);

        if ($given < $amount) {
            return PaymentResult::failed('The cash received ('.number_format($given / 100, 2).') is less than the amount ('.number_format($amount / 100, 2).').');
        }
        $change = $given - $amount;

        return PaymentResult::succeeded(
            null,
            $change > 0 ? 'Paid in cash. Change '.number_format($change / 100, 2).'.' : 'Paid in cash.',
            ['tendered' => number_format($given / 100, 2, '.', ''), 'change' => number_format($change / 100, 2, '.', '')],
        );
    }

    public function status(Payment $payment): PaymentResult
    {
        return $payment->status === Payment::SUCCEEDED
            ? PaymentResult::succeeded($payment->reference, 'Paid in cash.')
            : PaymentResult::failed('Cash payments finish at once; this one did not.');
    }

    /** The cashier hands the cash back; the core records it against the till. */
    public function refund(Payment $payment, string $amount, string $reason): PaymentResult
    {
        return PaymentResult::succeeded(null, 'Cash refunded: '.$amount.'.');
    }

    public function test(): array
    {
        return ['ok' => true, 'message' => 'Cash needs no connection.'];
    }
}
