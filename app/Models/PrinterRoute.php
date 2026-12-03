<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrinterRoute extends Model
{
    protected $fillable = ['target', 'device_id', 'mode'];
}
