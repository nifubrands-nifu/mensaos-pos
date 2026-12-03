<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'parent_id', 'name', 'color', 'is_light', 'position', 'external_code', 'image_sha', 'exempt_taxes'];

    protected function casts(): array
    {
        return ['is_light' => 'boolean', 'exempt_taxes' => 'array'];
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position');
    }

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'category_items')->withPivot('position')->orderByPivot('position');
    }
}
