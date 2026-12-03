<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrintTemplate extends Model
{
    protected $primaryKey = 'kind';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['kind', 'settings', 'updated_by_staff_id'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
