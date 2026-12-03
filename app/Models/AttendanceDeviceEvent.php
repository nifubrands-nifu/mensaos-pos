<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceDeviceEvent extends Model
{
    protected $fillable = ['plugin_id', 'device_serial', 'device_pin', 'event', 'occurred_at', 'staff_id', 'result'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
