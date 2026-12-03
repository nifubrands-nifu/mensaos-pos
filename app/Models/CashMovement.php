<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['shift_id', 'type', 'amount', 'reason', 'staff_id', 'authorized_by_id', 'type_code', 'type_name', 'reference'];
}
