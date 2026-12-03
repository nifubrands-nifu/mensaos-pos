<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentEvent extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = ['payment_id', 'type', 'status_after', 'detail'];

    protected function casts(): array
    {
        return ['detail' => 'array'];
    }
}
