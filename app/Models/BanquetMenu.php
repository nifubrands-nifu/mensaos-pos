<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BanquetMenu extends Model
{
    protected $fillable = ['name', 'notes', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
