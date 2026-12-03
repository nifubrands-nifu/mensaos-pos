<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeletionReason extends Model
{
    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['code', 'name', 'requires_comment', 'writes_off_stock', 'allow_house', 'allow_waiter', 'allow_employee', 'position', 'is_active'];

    protected function casts(): array
    {
        return ['requires_comment' => 'boolean', 'writes_off_stock' => 'boolean', 'allow_house' => 'boolean', 'allow_waiter' => 'boolean', 'allow_employee' => 'boolean', 'is_active' => 'boolean'];
    }
}
