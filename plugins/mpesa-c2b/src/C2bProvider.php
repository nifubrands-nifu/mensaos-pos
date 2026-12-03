<?php

namespace Plugins\MpesaC2b;

use App\Models\Payment;
use App\Plugins\AbstractPaymentProvider;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Services\Sync\BackOfficeMpesa;

/**
 * M-Pesa C2B: the guest pays the paybill (or till) number themselves. Each payment gets an account number to type (P + payment number). The Back
 * Office receives Safaricom's confirmation; this plugin finds it by account number, or by the M-Pesa code the guest shows, and claims it once.
 * Paying less than asked settles only what arrived; paying more settles the bill and the extra is flagged for a person.
 */
class C2bProvider extends AbstractPaymentProvider
{
    public function tender(): array
    {
        return [
            'label' => 'M-Pesa Paybill/Till', 'method' => 'mobile_money', 'async' => true, 'min_amount' => 1.0, 'currencies' => ['KES'],
            'fields' => [
                ['key' => 'code', 'label' => 'M-Pesa code (only if the guest already paid)', 'type' => 'text', 'required' => false, 'placeholder' => 'e.g. QK12ABC345'],
            ],
        ];
    }

    protected function ref(int $paymentId): string
    {
        return strtoupper((string) $this->cfg('account_prefix', 'P')).$paymentId;
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        if (! BackOfficeMpesa::enabled()) {
            return PaymentResult::failed('This needs the Back Office connection, and this till is not connected.');
        }
        $relay = BackOfficeMpesa::relay();
        if (! $relay) {
            return PaymentResult::failed('The Back Office could not be reached. Try again, or use another way to pay.');
        }
        if (empty($relay['enabled']) || empty($relay['shortcode'])) {
            return PaymentResult::failed('M-Pesa paybill/till payments are not switched on in the Back Office.');
        }
        $ref = $this->ref($request->paymentId);
        $code = trim((string) $request->field('code', ''));
        $pending = PaymentResult::pending($ref, 'Ask the guest to pay '.$request->currency.' '.$request->amount.' to '.$relay['shortcode'].', account number '.$ref.'. This screen updates by itself when the money arrives.', ['shortcode' => $relay['shortcode']]);
        if ($code === '') {
            return $pending;
        }

        return $this->useCode($code, $ref, $request->amount, $request->orderId, $pending);
    }

    public function status(Payment $payment): PaymentResult
    {
        $ref = (string) $payment->reference;
        if (! BackOfficeMpesa::enabled()) {
            return PaymentResult::pending($ref, 'Waiting. This till is not connected to the Back Office.');
        }
        try {
            $found = BackOfficeMpesa::byRef($ref);
        } catch (\Throwable) {
            return PaymentResult::pending($ref, 'Could not reach the Back Office just now. Still waiting.');
        }
        if (! $found) {
            return PaymentResult::pending($ref, 'Waiting for the guest to pay account number '.$ref.'.');
        }

        return $this->useTx($found[0], $ref, (string) number_format((float) $payment->amount, 2, '.', ''), (int) $payment->order_id, PaymentResult::pending($ref, 'Waiting.'));
    }

    /** The cashier types the code the guest shows on their phone. */
    public function claimCode(Payment $payment, string $code): PaymentResult
    {
        return $this->useCode(trim($code), (string) $payment->reference, (string) number_format((float) $payment->amount, 2, '.', ''), (int) $payment->order_id,
            PaymentResult::pending((string) $payment->reference, 'Waiting for the guest to pay.'));
    }

    protected function useCode(string $code, string $ref, string $amount, int $orderId, PaymentResult $else): PaymentResult
    {
        try {
            $tx = BackOfficeMpesa::byCode($code);
        } catch (\Throwable) {
            return PaymentResult::pending($ref, 'Could not reach the Back Office to check that code. Try again.');
        }
        if (! $tx) {
            return PaymentResult::pending($ref, 'No M-Pesa payment with the code '.strtoupper($code).' has arrived yet. It can take a minute; check the code and try again.');
        }

        return $this->useTx($tx, $ref, $amount, $orderId, $else);
    }

    /** @param array<string, mixed> $tx */
    protected function useTx(array $tx, string $ref, string $amount, int $orderId, PaymentResult $else): PaymentResult
    {
        if ($tx['status'] === 'failed') {
            return PaymentResult::failed('That M-Pesa payment failed.', $ref);
        }
        if ($tx['status'] === 'claimed' && (string) ($tx['order_ref'] ?? '') !== (string) $orderId) {
            return PaymentResult::pending($ref, 'That M-Pesa code was already used for another bill.');
        }
        $asked = (int) round((float) $amount * 100);
        $got = (int) $tx['amount_cents'];
        try {
            BackOfficeMpesa::claim((string) $tx['trans_id'], (string) $orderId);
        } catch (\Throwable $e) {
            return PaymentResult::pending($ref, $e->getMessage() ?: 'Could not claim the payment. Try again.');
        }
        $meta = ['received' => number_format($got / 100, 2, '.', '')];
        if ($got < $asked) {
            $meta['settled_amount'] = number_format($got / 100, 2, '.', '');
            $meta['underpaid'] = number_format(($asked - $got) / 100, 2, '.', '');
        } elseif ($got > $asked) {
            $meta['overpaid'] = number_format(($got - $asked) / 100, 2, '.', '');
        }
        $msg = 'Paid by M-Pesa ('.$tx['trans_id'].').'.($got < $asked ? ' Only '.number_format($got / 100, 2).' arrived; the rest is still due.' : ($got > $asked ? ' The guest paid '.number_format(($got - $asked) / 100, 2).' too much: refund or credit it.' : ''));

        return PaymentResult::succeeded((string) $tx['trans_id'], $msg, $meta, (string) $tx['trans_id']);
    }

    public function test(): array
    {
        if (! BackOfficeMpesa::enabled()) {
            return ['ok' => false, 'message' => 'This till is not connected to a Back Office.'];
        }
        $r = BackOfficeMpesa::relay();

        return ! $r ? ['ok' => false, 'message' => 'The Back Office could not be reached.']
            : (! empty($r['enabled']) && ! empty($r['shortcode']) ? ['ok' => true, 'message' => 'Connected. Guests pay '.$r['shortcode'].' ('.$r['environment'].').'] : ['ok' => false, 'message' => 'M-Pesa is not switched on in the Back Office.']);
    }
}
