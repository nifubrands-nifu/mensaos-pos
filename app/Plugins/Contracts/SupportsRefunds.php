<?php

namespace App\Plugins\Contracts;

use App\Models\Payment;
use App\Plugins\Payments\PaymentResult;

/**
 * Optional: a payment plugin that can send money back itself. Without it, the core only lets a manager record a
 * refund that was paid back outside the POS ("refunded manually"). Return succeeded only when the money has
 * really been sent back (or, for cash, handed over).
 */
interface SupportsRefunds
{
    public function refund(Payment $payment, string $amount, string $reason): PaymentResult;
}
