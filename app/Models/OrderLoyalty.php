<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderLoyalty extends Model
{
    protected $table = 'order_loyalty';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['applied' => 'array', 'combos' => 'array', 'notes' => 'array'];
    }
}
