<?php

namespace App\Plugins\Contracts;

use App\Models\Payment;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Plugins\Payments\WebhookEvent;
use Illuminate\Http\Request;

/**
 * What a payment plugin implements. The core knows nothing about M-Pesa, Pesapal or any other service:
 * it asks the provider to charge, asks again for the status, and passes webhooks through.
 *
 * Rules every provider follows:
 *  - Never throw for an ordinary failure (declined, bad number, provider down): return PaymentResult::failed().
 *    The core also guards every call, so an exception cannot break the POS, but the message would be generic.
 *  - Never return succeeded without the provider's confirmation.
 *  - Never put secrets in a result message or meta.
 */
interface PaymentProvider
{
    /**
     * How the tender looks and behaves.
     *
     * @return array{
     *   label: string, method: string, async: bool,
     *   fields: list<array{key: string, label: string, type: string, required?: bool, placeholder?: string}>,
     *   whole_amount?: bool, min_amount?: float, max_amount?: float, currencies?: list<string>, change?: bool
     * }
     */
    public function tender(): array;

    public function charge(PaymentRequest $request): PaymentResult;

    /** Asks the provider where a pending payment stands. */
    public function status(Payment $payment): PaymentResult;

    /** Reads a callback. Return null when the request is not a valid callback for this plugin. */
    public function webhook(Request $request): ?WebhookEvent;

    /** A real round trip that proves the configuration works (for example fetch a token). @return array{ok: bool, message: string} */
    public function test(): array;

    /**
     * Plugin-specific buttons declared in the manifest "actions" (for example "Register IPN").
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, message: string, config?: array<string, mixed>}  config is merged into the plugin's saved settings
     */
    public function action(string $id, array $input = []): array;
}
