<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CategoryItem extends Model
{
    protected $table = 'category_items';

    protected $fillable = ['category_id','item_id','position'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [];
    }
}
