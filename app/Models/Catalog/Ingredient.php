<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;

class Ingredient extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'name', 'unit', 'is_container', 'tare_kg'];

    protected function casts(): array
    {
        return ['is_container' => 'boolean', 'tare_kg' => 'float'];
    }
}
