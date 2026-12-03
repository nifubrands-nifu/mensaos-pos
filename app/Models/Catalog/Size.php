<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Size extends Model
{
    protected $table = 'sizes';

    protected $fillable = ['size_scale_id','name','position','is_default'];

    public $timestamps = false;

    public function scale(): BelongsTo
    {
        return $this->belongsTo(SizeScale::class, 'size_scale_id');
    }

    protected function casts(): array
    {
        return ['is_default'=>'boolean'];
    }
}
