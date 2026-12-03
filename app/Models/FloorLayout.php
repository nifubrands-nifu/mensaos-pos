<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FloorLayout extends Model
{
    protected $fillable = ['name', 'is_current', 'created_by_staff_id'];

    protected function casts(): array
    {
        return ['is_current' => 'boolean'];
    }
}
