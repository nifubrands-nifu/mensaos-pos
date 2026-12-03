<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FiscalReceipt extends Model
{
    protected $fillable = ['order_id', 'kind', 'refund_id', 'original_reference', 'plugin_id', 'status', 'attempts', 'next_attempt_at', 'last_error', 'reference', 'submitted_at', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'next_attempt_at' => 'datetime', 'submitted_at' => 'datetime'];
    }
}
