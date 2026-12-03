<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of a booking's deposit ledger: deposit (money in), refund (money out) or applied (spent on the bill). */
class ReservationPayment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['reservation_id', 'type', 'amount', 'method', 'reference', 'reason', 'order_id', 'payment_id', 'shift_id', 'staff_id', 'authorized_by_id', 'idempotency_key'];
}
