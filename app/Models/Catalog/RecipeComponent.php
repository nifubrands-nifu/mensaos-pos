<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;

class RecipeComponent extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $fillable = ['item_id', 'ingredient_id', 'qty'];

    protected function casts(): array
    {
        return ['qty' => 'float'];
    }
}
