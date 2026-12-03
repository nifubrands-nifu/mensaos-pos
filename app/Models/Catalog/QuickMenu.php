<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuickMenu extends Model
{
    protected $table = 'quick_menus';

    protected $fillable = ['code', 'name', 'position', 'external_code', 'weekdays'];

    public $timestamps = false;
    public function items(): BelongsToMany { return $this->belongsToMany(Item::class, 'quick_menu_items')->withPivot('position')->orderByPivot('position'); }

    protected function casts(): array
    {
        return ['weekdays' => 'array'];
    }
}
