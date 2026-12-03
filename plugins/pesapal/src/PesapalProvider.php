<?php

namespace Plugins\Pesapal;

use App\Models\Payment;
use App\Plugins\AbstractPaymentProvider;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Plugins\Payments\WebhookEvent;
use Illuminate\Http\Request;

/** Pesapal API 3.0. The guest pays on Pesapal's page; we learn the result from the IPN and by asking. */
class PesapalProvider extends AbstractPaymentProvider
{
    private function base(): string
    {
        return $this->cfg('environment', 'sandbox') === 'live' ? 'https://pay.pesapal.com/v3' : 'https://cybqa.pesapal.com/pesapalv3';
    }

    public function tender(): array
    {
        return [
            'label' => 'Card / Pesapal', 'method' => 'card', 'async' => true,
            'fields' => [
                ['key' => 'phone', 'label' => 'Guest phone (optional)', 'type' => 'text', 'required' => false],
                ['key' => 'email', 'label' => 'Guest email (optional)', 'type' => 'text', 'required' => false],
            ],
        ];
    }

    private function token(): ?string
    {
        return $this->cachedToken('auth', 240, function () {
            $r = $this->http()->post($this->base().'/api/Auth/RequestToken', [
                'consumer_key' => $this->cfg('consumer_key'), 'consumer_secret' => $this->cfg('consumer_secret'),
            ]);

            return $r->successful() && ! $r->json('error') ? $r->json('token') : null;
        });
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        if (! $this->cfg('ipn_id')) {
            return PaymentResult::failed('Pesapal is not finished being set up: register the IPN in the plugin settings.');
        }
        $token = $this->token();
        if (! $token) {
            return PaymentResult::failed('Could not sign in to Pesapal. Check the keys in the plugin settings.');
        }
        $email = trim((string) $request->field('email', '')) ?: (string) $this->cfg('notify_email', 'guest@example.com');
        $phone = preg_replace('/\D+/', '', (string) $request->field('phone', ''));

        $r = $this->http()->withToken($token)->post($this->base().'/api/Transactions/SubmitOrderRequest', [
            'id' => $request->merchantRef,
            'currency' => $request->currency,
            'amount' => (float) $request->amount,
            'description' => mb_substr($request->description, 0, 100) ?: 'Payment',
            'callback_url' => $request->webhookUrl,
            'notification_id' => $this->cfg('ipn_id'),
            'billing_address' => array_filter(['email_address' => $email, 'phone_number' => $phone ?: null]),
        ]);

        $tracking = $r->json('order_tracking_id');
        $url = $r->json('redirect_url');
        if ($r->successful() && $tracking && $url) {
            return PaymentResult::pending($tracking, 'Show the guest the payment link. Waiting for them to pay.', [], ['type' => 'link', 'url' => $url, 'text' => 'Open the Pesapal payment page']);
        }

        return PaymentResult::failed((string) ($r->json('error.message') ?: $r->json('message') ?: 'Pesapal did not accept the request.'));
    }

    public function status(Payment $payment): PaymentResult
    {
        if (! $payment->reference) {
            return PaymentResult::failed('The order never reached Pesapal.');
        }
        $token = $this->token();
        if (! $token) {
            return PaymentResult::pending($payment->reference, 'Could not reach Pesapal just now. Still waiting.');
        }
        $r = $this->http()->withToken($token)->get($this->base().'/api/Transactions/GetTransactionStatusByOrderTrackingId', ['orderTrackingId' => $payment->reference]);
        if (! $r->successful()) {
            return PaymentResult::pending($payment->reference, 'Waiting for the guest to pay.');
        }

        $word = strtoupper((string) $r->json('payment_status_description'));
        $code = $r->json('status_code');
        $confirmation = $r->json('confirmation_code');
        $method = $r->json('payment_method');

        if ($word === 'COMPLETED' || (int) $code === 1) {
            return PaymentResult::succeeded($payment->reference, 'Paid through Pesapal'.($method ? ' ('.$method.')' : '').'.', array_filter(['pesapal_method' => $method]), $confirmation ?: null);
        }
        if (in_array($word, ['FAILED', 'INVALID', 'REVERSED'], true) || in_array((int) $code, [2, 3], true) && $word !== '') {
            return PaymentResult::failed('Pesapal reports the payment as '.strtolower($word).'.', $payment->reference);
        }

        return PaymentResult::pending($payment->reference, 'Waiting for the guest to pay.');
    }

    public function webhook(Request $request): ?WebhookEvent
    {
        // The IPN only says "this order changed" (GET or POST); the core asks status() for the truth.
        $tracking = $request->input('OrderTrackingId') ?: $request->json('OrderTrackingId');
        if (! is_string($tracking) || $tracking === '') {
            return null;
        }

        return new WebhookEvent($tracking, null);
    }

    public function action(string $id, array $input = []): array
    {
        if ($id !== 'register_ipn') {
            return parent::action($id, $input);
        }
        $base = rtrim((string) $this->cfg('callback_base_url', ''), '/');
        if ($base === '') {
            return ['ok' => false, 'message' => 'Set the public address of this POS first.'];
        }
        $token = $this->token();
        if (! $token) {
            return ['ok' => false, 'message' => 'Could not sign in to Pesapal. Check the keys.'];
        }
        // Pesapal calls this URL on every status change; the payment-specific token URL is given per order as callback_url,
        // so the IPN points at the same plugin endpoint through the manager-built URL passed in $input.
        $url = (string) ($input['webhook_url'] ?? '');
        if ($url === '') {
            return ['ok' => false, 'message' => 'No callback address available.'];
        }
        $r = $this->http()->withToken($token)->post($this->base().'/api/URLSetup/RegisterIPN', ['url' => $url, 'ipn_notification_type' => 'GET']);
        if ($r->successful() && $r->json('ipn_id')) {
            return ['ok' => true, 'message' => 'IPN registered.', 'config' => ['ipn_id' => $r->json('ipn_id')]];
        }

        return ['ok' => false, 'message' => (string) ($r->json('error.message') ?: 'Pesapal refused the IPN address.')];
    }

    public function test(): array
    {
        if (! $this->cfg('consumer_key') || ! $this->cfg('consumer_secret')) {
            return ['ok' => false, 'message' => 'Fill in the consumer key and secret first.'];
        }

        return $this->token()
            ? ['ok' => true, 'message' => 'Signed in to Pesapal ('.$this->cfg('environment', 'sandbox').').'.($this->cfg('ipn_id') ? '' : ' Register the IPN next.')]
            : ['ok' => false, 'message' => 'Pesapal rejected the keys.'];
    }
}
