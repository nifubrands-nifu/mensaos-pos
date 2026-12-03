<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletCache extends Model
{
    protected $table = 'wallet_cache';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'cached_at' => 'datetime'];
    }
}
