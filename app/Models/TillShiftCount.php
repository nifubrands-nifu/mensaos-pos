<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One entry of the cash count when a till is closed. */
class TillShiftCount extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['shift_id', 'attempt', 'amount', 'staff_id'];
}
