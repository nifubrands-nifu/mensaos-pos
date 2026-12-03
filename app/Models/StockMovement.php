<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = ['ingredient_id', 'order_id', 'order_item_id', 'qty', 'reason', 'created_by_staff_id'];

    protected function casts(): array
    {
        return ['qty' => 'float'];
    }
}
