<?php

namespace App\Plugins\Payments;

/** What the core hands a provider to start one payment. Amounts are strings with two decimals ("12.50"). */
final class PaymentRequest
{
    /**
     * @param  array<string, mixed>  $fields  what the cashier typed for this tender (phone number, cash received ...)
     */
    public function __construct(
        public readonly int $paymentId,
        public readonly int $orderId,
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $merchantRef,     // unique per payment; send it to the provider as your reference
        public readonly string $description,
        public readonly array $fields,
        public readonly string $webhookUrl,      // where the provider should call back (already carries the secret token)
    ) {}

    public function field(string $key, mixed $default = null): mixed
    {
        return $this->fields[$key] ?? $default;
    }
}
