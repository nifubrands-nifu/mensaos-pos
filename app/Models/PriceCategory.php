<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceCategory extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'name', 'price_list_id', 'is_active', 'external_code'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
