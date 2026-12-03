<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscountPreset extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'name', 'type', 'value', 'sign', 'stackable', 'discretionary', 'position', 'is_active'];

    protected function casts(): array
    {
        return [
            'value' => 'float', 'sign' => 'integer', 'stackable' => 'boolean', 'discretionary' => 'boolean', 'is_active' => 'boolean',
        ];
    }
}
