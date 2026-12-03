<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModifierOption extends Model
{
    protected $table = 'modifier_options';

    protected $fillable = ['modifier_group_id','name','price_delta','is_default','position','default_qty','max_qty','hide_if_default','ingredient_id','ingredient_qty','production_place_id'];

    public $timestamps = false;

    public function group(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class, 'modifier_group_id');
    }

    protected function casts(): array
    {
        return ['price_delta'=>'decimal:2','is_default'=>'boolean','hide_if_default'=>'boolean','default_qty'=>'integer','max_qty'=>'integer','ingredient_qty'=>'float'];
    }
}
