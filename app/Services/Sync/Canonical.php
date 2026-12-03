<?php

namespace App\Services\Sync;

/**
 * The checksum contract with the Back Office (same code on both sides): sha256 of the JSON of the package's `entities`, after
 * decoding to plain arrays, sorting object keys recursively, encoding with JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE.
 */
final class Canonical
{
    public static function checksum(mixed $v): string
    {
        return hash('sha256', json_encode(self::sorted(json_decode(json_encode($v), true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function sorted(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v);
        }

        return array_map([self::class, 'sorted'], $v);
    }
}
