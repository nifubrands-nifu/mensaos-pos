<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BarcodeJob extends Model
{
    protected $fillable = ['item_id', 'barcode', 'label_name', 'price', 'qty', 'status', 'staff_id', 'confirmed_at'];
}
