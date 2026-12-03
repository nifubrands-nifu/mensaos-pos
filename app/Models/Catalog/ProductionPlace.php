<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProductionPlace extends Model
{
    protected $fillable = ['code', 'name', 'external_code', 'is_active', 'capacity', 'kds_station'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'kds_station' => 'boolean'];
    }

    /** Find by code or name (case-insensitive), or create it from a name. Blank gives null. */
    public static function named(?string $name): ?self
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        $code = Str::slug(mb_substr($name, 0, 40)) ?: 'place';

        return self::firstOrCreate(['code' => $code], ['name' => mb_substr($name, 0, 80)]);
    }
}
