<?php

namespace Plugins\MpesaDaraja;

use App\Models\Payment;
use App\Plugins\AbstractPaymentProvider;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Plugins\Payments\WebhookEvent;
use App\Services\Sync\BackOfficeMpesa;
use Illuminate\Http\Request;

/** M-Pesa Express (STK push). Amounts must be whole shillings. */
class DarajaProvider extends AbstractPaymentProvider
{
    private function base(): string
    {
        return $this->cfg('environment', 'sandbox') === 'live' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
    }

    public function tender(): array
    {
        return [
            'label' => 'M-Pesa', 'method' => 'mobile_money', 'async' => true, 'whole_amount' => true, 'min_amount' => 1.0, 'currencies' => ['KES'],
            'fields' => [
                ['key' => 'phone', 'label' => 'Guest phone number', 'type' => 'text', 'required' => true, 'placeholder' => '07xx xxx xxx'],
            ],
        ];
    }

    /** 0712…, 712…, +254712…, 254712… → 254712… ; null when it does not look like a Kenyan mobile number. */
    public static function normalizePhone(string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', $raw);
        if (str_starts_with($d, '254')) {
            $d = substr($d, 3);
        } elseif (str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }

        return preg_match('/^[17]\d{8}$/', $d) ? '254'.$d : null;
    }

    private function token(): ?string
    {
        return $this->cachedToken('oauth', 3300, function () {
            $r = $this->http()->withBasicAuth((string) $this->cfg('consumer_key'), (string) $this->cfg('consumer_secret'))
                ->get($this->base().'/oauth/v1/generate', ['grant_type' => 'client_credentials']);

            return $r->successful() ? $r->json('access_token') : null;
        });
    }

    private function password(string $ts): string
    {
        return base64_encode($this->cfg('shortcode').$this->cfg('passkey').$ts);
    }

    /**
     * Safaricom must be able to reach the callback address. The Back Office is public and the till usually is not, so when the till is linked to a
     * Back Office the result goes there and the till asks for it (see status()). The till's own address is used otherwise.
     */
    private function callbackUrl(string $own): string
    {
        if ($this->cfg('via_backoffice', 'yes') === 'yes' && ($relay = BackOfficeMpesa::relay()) && ! empty($relay['stk_url'])) {
            return (string) $relay['stk_url'];
        }

        return $own;
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $phone = self::normalizePhone((string) $request->field('phone', ''));
        if (! $phone) {
            return PaymentResult::failed('That does not look like a Safaricom number. Use 07xx xxx xxx.');
        }
        $token = $this->token();
        if (! $token) {
            return PaymentResult::failed('Could not sign in to M-Pesa. Check the keys in the plugin settings.');
        }
        $ts = now('Africa/Nairobi')->format('YmdHis');
        $type = $this->cfg('transaction_type', 'CustomerPayBillOnline');
        $party = $type === 'CustomerBuyGoodsOnline' ? ($this->cfg('till_number') ?: $this->cfg('shortcode')) : $this->cfg('shortcode');

        $r = $this->http()->withToken($token)->post($this->base().'/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $this->cfg('shortcode'),
            'Password' => $this->password($ts),
            'Timestamp' => $ts,
            'TransactionType' => $type,
            'Amount' => (int) round((float) $request->amount),
            'PartyA' => $phone,
            'PartyB' => $party,
            'PhoneNumber' => $phone,
            'CallBackURL' => $this->callbackUrl($request->webhookUrl),
            'AccountReference' => mb_substr($request->merchantRef, 0, 12),
            'TransactionDesc' => mb_substr($request->description, 0, 13) ?: 'Payment',
        ]);

        if ($r->successful() && (string) $r->json('ResponseCode') === '0' && $r->json('CheckoutRequestID')) {
            return PaymentResult::pending($r->json('CheckoutRequestID'), 'Prompt sent to '.$phone.'. Waiting for the guest to enter their PIN.', ['phone' => substr($phone, 0, 6).'***'.substr($phone, -3)]);
        }

        return PaymentResult::failed((string) ($r->json('errorMessage') ?: $r->json('ResponseDescription') ?: 'M-Pesa did not accept the request.'));
    }

    public function status(Payment $payment): PaymentResult
    {
        if (! $payment->reference) {
            return PaymentResult::failed('The prompt never reached M-Pesa.');
        }
        // The Back Office has the callback: its answer is the quickest and does not depend on Safaricom's query limits.
        if (BackOfficeMpesa::enabled()) {
            try {
                $tx = BackOfficeMpesa::stk((string) $payment->reference);
            } catch (\Throwable) {
                $tx = null;
            }
            if ($tx && $tx['status'] === 'failed') {
                return PaymentResult::failed((string) (($tx['failure'] ?? null) ?: 'M-Pesa declined the payment.'), $payment->reference);
            }
            if ($tx && in_array($tx['status'], ['received', 'claimed'], true) && (int) $tx['amount_cents'] === (int) round((float) $payment->amount * 100)) {
                try {
                    $tx['trans_id'] && $tx['status'] === 'received' && BackOfficeMpesa::claim((string) $tx['trans_id'], (string) $payment->order_id);
                } catch (\Throwable) {
                    // matching it to the bill in the report can wait: the payment itself is settled
                }

                return PaymentResult::succeeded($tx['trans_id'] ?: $payment->reference, 'Paid by M-Pesa'.($tx['trans_id'] ? ' ('.$tx['trans_id'].')' : '').'.', [], $tx['trans_id']);
            }
        }
        $token = $this->token();
        if (! $token) {
            return PaymentResult::pending($payment->reference, 'Could not reach M-Pesa just now. Still waiting.');
        }
        $ts = now('Africa/Nairobi')->format('YmdHis');
        $r = $this->http()->withToken($token)->post($this->base().'/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => $this->cfg('shortcode'),
            'Password' => $this->password($ts),
            'Timestamp' => $ts,
            'CheckoutRequestID' => $payment->reference,
        ]);

        // While the guest is still deciding Safaricom answers with an error body ("being processed").
        if (! $r->successful() || $r->json('ResultCode') === null) {
            return PaymentResult::pending($payment->reference, 'Waiting for the guest to enter their PIN.');
        }

        return $this->fromCode((string) $r->json('ResultCode'), (string) $r->json('ResultDesc'), $payment->reference, []);
    }

    private function fromCode(string $code, string $desc, ?string $ref, array $meta, ?string $receipt = null): PaymentResult
    {
        if ($code === '0') {
            return PaymentResult::succeeded($receipt ?: $ref, 'Paid by M-Pesa'.($receipt ? ' ('.$receipt.')' : '').'.', $meta, $receipt);
        }
        $why = match ($code) {
            '1' => 'The guest does not have enough money in M-Pesa.',
            '1025', '1019', '1001' => 'The prompt could not be delivered. Try again.',
            '1032' => 'The guest cancelled on their phone.',
            '1037' => 'The guest did not answer the prompt in time.',
            '2001' => 'Wrong M-Pesa PIN entered.',
            default => $desc ?: 'M-Pesa declined the payment.',
        };

        return PaymentResult::failed($why, $ref, $meta);
    }

    public function webhook(Request $request): ?WebhookEvent
    {
        $cb = $request->json('Body.stkCallback');
        if (! is_array($cb) || empty($cb['CheckoutRequestID'])) {
            return null;
        }
        // The callback is not signed, so the core re-checks with status() before it trusts a success.
        $receipt = null;
        $meta = [];
        foreach ((array) ($cb['CallbackMetadata']['Item'] ?? []) as $item) {
            if (($item['Name'] ?? '') === 'MpesaReceiptNumber') {
                $receipt = (string) ($item['Value'] ?? '');
            }
        }
        foreach ((array) ($cb['CallbackMetadata']['Item'] ?? []) as $item) {
            if (($item['Name'] ?? '') === 'Amount') {
                $meta['callback_amount'] = (float) ($item['Value'] ?? 0);   // kept so an early callback can be checked when its payment appears
            }
        }
        $result = $this->fromCode((string) ($cb['ResultCode'] ?? ''), (string) ($cb['ResultDesc'] ?? ''), $cb['CheckoutRequestID'], $meta, $receipt);

        // The address carries the till's own secret, so a callback that names a payment we started, with the amount we asked for and a receipt,
        // is believed as it stands. Anything that does not add up is checked with Safaricom (status()) before it counts.
        $p = null;
        if ($result->status === PaymentResult::SUCCEEDED && $receipt) {
            $paid = null;
            foreach ((array) ($cb['CallbackMetadata']['Item'] ?? []) as $item) {
                if (($item['Name'] ?? '') === 'Amount') {
                    $paid = (float) ($item['Value'] ?? 0);
                }
            }
            $p = Payment::where('plugin_id', $this->pluginId)->where('reference', $cb['CheckoutRequestID'])->first();
            if ($p && $paid !== null && abs($paid - (float) $p->amount) < 0.005) {
                return new WebhookEvent($cb['CheckoutRequestID'], $result);
            }
        }

        // No payment carries this id yet: the callback beat our own request's answer. Keep it with its amount; the core checks the amount once the payment exists.
        if (! $p && $result->status === PaymentResult::SUCCEEDED && $receipt && isset($meta['callback_amount'])) {
            return new WebhookEvent($cb['CheckoutRequestID'], $result);
        }

        return new WebhookEvent($cb['CheckoutRequestID'], $result->status === PaymentResult::SUCCEEDED ? null : $result);
    }

    public function test(): array
    {
        foreach (['consumer_key', 'consumer_secret', 'shortcode', 'passkey'] as $k) {
            if (! $this->cfg($k)) {
                return ['ok' => false, 'message' => 'Fill in '.$k.' first.'];
            }
        }

        return $this->token()
            ? ['ok' => true, 'message' => 'Signed in to Daraja ('.$this->cfg('environment', 'sandbox').').']
            : ['ok' => false, 'message' => 'Daraja rejected the keys.'];
    }
}
