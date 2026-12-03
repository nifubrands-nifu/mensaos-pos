<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Section extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'sort_order', 'flag_minutes', 'urgent_minutes', 'external_code'];

    public function tables(): HasMany
    {
        return $this->hasMany(RestaurantTable::class);
    }
}
