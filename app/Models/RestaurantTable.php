<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RestaurantTable extends Model
{
    protected $table = 'restaurant_tables';

    public $timestamps = false;

    protected $fillable = ['section_id', 'label', 'shape', 'pos_x', 'pos_y', 'seats'];

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }
}
