<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Company extends Model
{
    protected $fillable = ['name', 'contact_name', 'phone', 'email', 'address', 'tax_pin', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
