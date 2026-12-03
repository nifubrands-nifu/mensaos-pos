<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Item extends Model
{
    protected $fillable = [
        'sku', 'name', 'icon', 'course', 'has_allergens', 'allergens', 'weight', 'description',
        'nutrition', 'size_scale_id', 'is_active', 'is_weighed', 'adjust_weight_after_cook',
        'scheme_code', 'is_splittable', 'weight_portions', 'default_course_no', 'barcode', 'external_code', 'production_place_id', 'color', 'image_sha', 'recipe_cook_sec', 'recipe_cook_peak_sec', 'exempt_taxes', 'own_tax_only',
    ];

    protected function casts(): array
    {
        return [
            'has_allergens' => 'boolean', 'allergens' => 'array', 'nutrition' => 'array', 'is_active' => 'boolean',
            'is_weighed' => 'boolean', 'adjust_weight_after_cook' => 'boolean', 'is_splittable' => 'boolean', 'weight_portions' => 'array', 'exempt_taxes' => 'array', 'own_tax_only' => 'boolean',
        ];
    }

    public function sizeScale(): BelongsTo
    {
        return $this->belongsTo(SizeScale::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ItemPrice::class);
    }

    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(ModifierGroup::class, 'item_modifier_groups')
            ->withPivot('position')->orderByPivot('position');
    }

    public function recipe(): HasMany
    {
        return $this->hasMany(RecipeComponent::class);
    }

    public function outOfStock(): HasOne
    {
        return $this->hasOne(OutOfStock::class);
    }
}
