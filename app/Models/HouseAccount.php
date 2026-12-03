<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An account a bill can be settled to without taking money: an employee's debt, a complimentary account, management... */
class HouseAccount extends Model
{
    protected $fillable = ['kind', 'name', 'staff_id', 'debt_limit', 'notes', 'is_active', 'external_code'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
