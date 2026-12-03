<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PriceList extends Model
{
    protected $table = 'price_lists';

    protected $fillable = ['code','name','is_default','priority','days','starts_at','ends_at','is_active','external_code','effective_from','effective_to'];


    protected function casts(): array
    {
        return ['days'=>'array','is_default'=>'boolean','is_active'=>'boolean','effective_from'=>'datetime','effective_to'=>'datetime'];
    }
}
