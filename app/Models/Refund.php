<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    protected $fillable = ['payment_id', 'order_id', 'plugin_id', 'method', 'amount', 'reason', 'status', 'manual', 'reference', 'message', 'staff_id', 'authorized_by_id', 'shift_id', 'idempotency_key'];

    protected function casts(): array
    {
        return ['manual' => 'boolean'];
    }

    /** Cents already paid back on a payment. */
    public static function refundedCents(int $paymentId): int
    {
        return (int) round(((float) self::where('payment_id', $paymentId)->where('status', 'succeeded')->sum('amount')) * 100);
    }
}
