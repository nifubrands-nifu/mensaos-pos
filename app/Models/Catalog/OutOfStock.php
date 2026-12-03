<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OutOfStock extends Model
{
    protected $table = 'out_of_stock';

    protected $fillable = ['item_id','balance','set_by_staff_id'];

    public function item(): BelongsTo { return $this->belongsTo(Item::class); }
    public function setBy(): BelongsTo { return $this->belongsTo(\App\Models\Staff::class, 'set_by_staff_id'); }

    protected function casts(): array
    {
        return ['balance'=>'decimal:3'];
    }
}
