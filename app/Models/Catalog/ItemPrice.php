<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ItemPrice extends Model
{
    protected $table = 'item_prices';

    protected $fillable = ['price_list_id','item_id','size_id','price'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['price'=>'decimal:2'];
    }
}
