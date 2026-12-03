<?php

namespace Plugins\AirtelMoney;

use App\Models\Payment;
use App\Plugins\AbstractPaymentProvider;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Plugins\Payments\WebhookEvent;
use Illuminate\Http\Request;

/** Airtel Money USSD push. Our merchant reference doubles as Airtel's transaction id. */
class AirtelProvider extends AbstractPaymentProvider
{
    private function base(): string
    {
        return $this->cfg('environment', 'sandbox') === 'live' ? 'https://openapi.airtel.africa' : 'https://openapiuat.airtel.africa';
    }

    public function tender(): array
    {
        return [
            'label' => 'Airtel Money', 'method' => 'mobile_money', 'async' => true, 'currencies' => [(string) $this->cfg('currency', 'KES')],
            'fields' => [
                ['key' => 'phone', 'label' => 'Guest Airtel number', 'type' => 'text', 'required' => true, 'placeholder' => '07xx xxx xxx'],
            ],
        ];
    }

    /** Airtel wants the number without the country code. */
    public function msisdn(string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', $raw);
        $dial = preg_replace('/\D+/', '', (string) $this->cfg('dial_code', '254'));
        if ($dial !== '' && str_starts_with($d, $dial)) {
            $d = substr($d, strlen($dial));
        }
        $d = ltrim($d, '0');

        return preg_match('/^\d{8,10}$/', $d) ? $d : null;
    }

    private function token(): ?string
    {
        return $this->cachedToken('oauth', 3000, function () {
            $r = $this->http()->post($this->base().'/auth/oauth2/token', [
                'client_id' => $this->cfg('client_id'), 'client_secret' => $this->cfg('client_secret'), 'grant_type' => 'client_credentials',
            ]);

            return $r->successful() ? $r->json('access_token') : null;
        });
    }

    private function headers(): array
    {
        return ['X-Country' => (string) $this->cfg('country', 'KE'), 'X-Currency' => (string) $this->cfg('currency', 'KES')];
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $msisdn = $this->msisdn((string) $request->field('phone', ''));
        if (! $msisdn) {
            return PaymentResult::failed('That does not look like an Airtel number.');
        }
        $token = $this->token();
        if (! $token) {
            return PaymentResult::failed('Could not sign in to Airtel Money. Check the keys in the plugin settings.');
        }
        $country = (string) $this->cfg('country', 'KE');
        $currency = (string) $this->cfg('currency', 'KES');
        $path = '/'.ltrim((string) $this->cfg('payments_path', '/merchant/v2/payments/'), '/');

        $r = $this->http()->withToken($token)->withHeaders($this->headers())->post($this->base().$path, [
            'reference' => mb_substr($request->description, 0, 40) ?: 'Payment',
            'subscriber' => ['country' => $country, 'currency' => $currency, 'msisdn' => $msisdn],
            'transaction' => ['amount' => (float) $request->amount, 'country' => $country, 'currency' => $currency, 'id' => $request->merchantRef],
        ]);

        $ok = $r->json('status.success');
        if ($r->successful() && ($ok === true || $ok === 'true')) {
            return PaymentResult::pending($request->merchantRef, 'Prompt sent. Waiting for the guest to enter their Airtel Money PIN.');
        }

        return PaymentResult::failed((string) ($r->json('status.message') ?: $r->json('error_description') ?: 'Airtel Money did not accept the request.'));
    }

    public function status(Payment $payment): PaymentResult
    {
        $token = $this->token();
        if (! $token) {
            return PaymentResult::pending($payment->merchant_ref, 'Could not reach Airtel just now. Still waiting.');
        }
        $r = $this->http()->withToken($token)->withHeaders($this->headers())->get($this->base().'/standard/v1/payments/'.rawurlencode($payment->merchant_ref));
        if (! $r->successful()) {
            return PaymentResult::pending($payment->merchant_ref, 'Waiting for the guest to enter their PIN.');
        }

        return $this->fromCode((string) $r->json('data.transaction.status'), (string) $r->json('data.transaction.message'), $payment->merchant_ref, $r->json('data.transaction.airtel_money_id'));
    }

    private function fromCode(string $code, string $message, string $ref, ?string $airtelId): PaymentResult
    {
        return match (strtoupper($code)) {
            'TS' => PaymentResult::succeeded($airtelId ?: $ref, 'Paid by Airtel Money'.($airtelId ? ' ('.$airtelId.')' : '').'.', [], $airtelId ?: null),
            'TF' => PaymentResult::failed($message ?: 'Airtel Money declined the payment.', $ref),
            'TA' => PaymentResult::failed('The guest did not answer the prompt in time.', $ref),
            default => PaymentResult::pending($ref, 'Waiting for the guest to enter their PIN.'),
        };
    }

    public function webhook(Request $request): ?WebhookEvent
    {
        $tx = $request->json('transaction');
        if (! is_array($tx) || empty($tx['id'])) {
            return null;
        }
        // Unsigned callback: the core confirms with status() before trusting it.
        return new WebhookEvent((string) $tx['id'], null);
    }

    public function test(): array
    {
        if (! $this->cfg('client_id') || ! $this->cfg('client_secret')) {
            return ['ok' => false, 'message' => 'Fill in the client id and secret first.'];
        }

        return $this->token()
            ? ['ok' => true, 'message' => 'Signed in to Airtel ('.$this->cfg('environment', 'sandbox').').']
            : ['ok' => false, 'message' => 'Airtel rejected the keys.'];
    }
}
