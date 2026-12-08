<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    public $timestamps = false;

    protected $fillable = ['number', 'name', 'mode', 'value', 'stackable', 'is_active', 'expires_at', 'max_uses'];

    protected function casts(): array
    {
        return ['value' => 'float', 'stackable' => 'boolean', 'is_active' => 'boolean', 'expires_at' => 'datetime'];
    }
}
