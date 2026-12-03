<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReservationItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['reservation_id', 'item_id', 'qty', 'note'];
}
