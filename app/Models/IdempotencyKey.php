<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = ['staff_id', 'key', 'fingerprint', 'status_code', 'response'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
