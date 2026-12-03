<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\DB;

/** Small key/value store for sync bookkeeping (table sync_kv). */
final class SyncState
{
    public static function get(string $key, mixed $default = null): mixed
    {
        $v = DB::table('sync_kv')->where('key', $key)->value('value');

        return $v === null ? $default : json_decode($v, true);
    }

    public static function put(string $key, mixed $value): void
    {
        DB::table('sync_kv')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
    }
}
