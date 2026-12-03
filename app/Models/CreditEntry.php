<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['account_id', 'type', 'amount', 'order_id', 'payment_id', 'method', 'reference', 'note', 'shift_id', 'staff_id', 'authorized_by_id'];
}
