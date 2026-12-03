<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModifierGroup extends Model
{
    protected $table = 'modifier_groups';

    protected $fillable = ['code','title','min_select','max_select','is_optional_for_all','external_code','cook_together','cooking_type','production_place_id'];

    public $timestamps = false;
    public function options(): HasMany { return $this->hasMany(ModifierOption::class)->orderBy('position'); }

    protected function casts(): array
    {
        return ['is_optional_for_all' => 'boolean'];
    }
}
