<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderGuest extends Model
{
    public $timestamps = false;

    protected $fillable = ['order_id', 'sequence_no', 'display_name', 'moved_from_order_id'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
