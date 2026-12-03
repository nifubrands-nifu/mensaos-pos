<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tip extends Model
{
    public const KINDS = ['tip' => 'Tip', 'charity' => 'Charitable contribution'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['voided_at' => 'datetime'];
    }

    public function scopeLive($q)
    {
        return $q->whereNull('voided_at');
    }
}
