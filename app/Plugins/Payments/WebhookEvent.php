<?php

namespace App\Plugins\Payments;

/** A provider callback, reduced to "which payment" and, when the callback itself is conclusive, the outcome. */
final class WebhookEvent
{
    /** @param PaymentResult|null $result null means "something changed, ask the provider" (the core then calls status()) */
    public function __construct(public readonly string $reference, public readonly ?PaymentResult $result = null) {}
}
