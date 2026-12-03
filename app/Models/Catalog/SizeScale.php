<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SizeScale extends Model
{
    protected $table = 'size_scales';

    protected $fillable = ['code','name','external_code'];

    public $timestamps = false;
    public function sizes(): HasMany { return $this->hasMany(Size::class)->orderBy('position'); }

    protected function casts(): array
    {
        return [];
    }
}
