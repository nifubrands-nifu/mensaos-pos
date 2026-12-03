<?php

namespace Plugins\MpesaQr;

use App\Models\Payment;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Services\Sync\BackOfficeMpesa;
use Plugins\MpesaC2b\C2bProvider;

/**
 * M-Pesa QR: the till shows a Safaricom dynamic QR (made by the Back Office, which holds the keys) with the amount and till filled in. The guest scans
 * it in the M-PESA app and pays; the money arrives like any C2B payment and is found by reference, or, because a till QR often comes back without the
 * reference, by its exact amount and the time. If more than one payment of that amount arrived, nothing is guessed: the cashier enters the code.
 */
class QrProvider extends C2bProvider
{
    public function tender(): array
    {
        $t = parent::tender();
        $t['label'] = 'M-Pesa QR';

        return $t;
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
        if (empty($relay['qr_enabled'])) {
            return PaymentResult::failed('M-Pesa QR is not switched on in the Back Office.');
        }
        $ref = $this->ref($request->paymentId);
        $code = trim((string) $request->field('code', ''));
        if ($code !== '') {
            return $this->useCode($code, $ref, $request->amount, $request->orderId, PaymentResult::pending($ref, 'Waiting for the guest to pay.'));
        }
        try {
            $qr = BackOfficeMpesa::qr((int) round((float) $request->amount * 100), $ref);
        } catch (\Throwable $e) {
            return PaymentResult::failed($e->getMessage() ?: 'The QR code could not be made.');
        }

        return PaymentResult::pending($ref, 'Ask the guest to scan the QR code with the M-PESA app and pay '.$request->currency.' '.$request->amount.'. This screen updates by itself when the money arrives.', ['qr_image' => $qr['image']]);
    }

    public function status(Payment $payment): PaymentResult
    {
        $ref = (string) $payment->reference;
        $amount = (string) number_format((float) $payment->amount, 2, '.', '');
        $wait = PaymentResult::pending($ref, 'Waiting for the guest to scan and pay.');
        if (! BackOfficeMpesa::enabled()) {
            return PaymentResult::pending($ref, 'Waiting. This till is not connected to the Back Office.');
        }
        try {
            $found = BackOfficeMpesa::byRef($ref);
            if (! $found && $payment->created_at) {
                $found = BackOfficeMpesa::byAmount((int) round((float) $amount * 100), $payment->created_at, $ref);
            }
        } catch (\Throwable) {
            return PaymentResult::pending($ref, 'Could not reach the Back Office just now. Still waiting.');
        }
        if (! $found) {
            return $wait;
        }
        if (count($found) > 1) {
            return PaymentResult::pending($ref, 'More than one payment of this amount has arrived. Ask the guest for their M-Pesa code and use "Enter M-Pesa code".');
        }

        return $this->useTx($found[0], $ref, $amount, (int) $payment->order_id, $wait);
    }
}
