<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaitlistEntry extends Model
{
    protected $fillable = ['name', 'phone', 'party_size', 'quoted_minutes', 'notes', 'status', 'joined_at', 'closed_at', 'order_id', 'created_by_staff_id', 'left_reason'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}
