<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceAdjustment extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'session_id', 'adjusted_by_staff_id', 'field', 'original_value', 'new_value', 'reason',
    ];

    protected function casts(): array
    {
        return ['original_value' => 'datetime', 'new_value' => 'datetime'];
    }
}
