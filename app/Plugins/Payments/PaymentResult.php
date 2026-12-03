<?php

namespace App\Plugins\Payments;

/**
 * A provider's answer. pending means "asked, the guest has not finished"; the core polls or waits for a webhook.
 * Never return succeeded unless the provider confirmed the money.
 */
final class PaymentResult
{
    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /**
     * @param  array<string, mixed>  $meta  safe, non-secret details to keep (receipt, tendered, change ...)
     * @param  array{type: string, url?: string, text?: string}|null  $action  something the cashier must show the guest (a pay link)
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $reference,
        public readonly string $message,
        public readonly array $meta = [],
        public readonly ?array $action = null,
        public readonly ?string $receipt = null,
    ) {}

    public static function succeeded(?string $reference, string $message = 'Paid.', array $meta = [], ?string $receipt = null): self
    {
        return new self(self::SUCCEEDED, $reference, $message, $meta, null, $receipt);
    }

    public static function pending(?string $reference, string $message = 'Waiting for the guest to confirm.', array $meta = [], ?array $action = null): self
    {
        return new self(self::PENDING, $reference, $message, $meta, $action);
    }

    public static function failed(string $message, ?string $reference = null, array $meta = []): self
    {
        return new self(self::FAILED, $reference, $message, $meta);
    }
}
