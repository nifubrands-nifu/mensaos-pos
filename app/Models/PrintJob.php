<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrintJob extends Model
{
    protected $fillable = ['order_id', 'kind', 'status', 'payload', 'created_by_staff_id', 'printed_at', 'attempts', 'last_error', 'next_attempt_at', 'device_id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'printed_at' => 'datetime', 'next_attempt_at' => 'datetime', 'preparing_at' => 'datetime', 'ready_at' => 'datetime'];
    }
}
