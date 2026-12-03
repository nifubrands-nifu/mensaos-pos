<?php

namespace App\Services\Sync;

/** Table numbering shared by the apply step: prefix + zero padded number, for a run of tables. */
final class FloorNumbering
{
    /** @return list<string> */
    public static function labels(array $d): array
    {
        $prefix = preg_replace('/[^A-Za-z0-9]/', '', (string) ($d['table_prefix'] ?? ''));
        $first = max(0, (int) ($d['first_number'] ?? 1));
        $count = max(0, min(200, (int) ($d['table_count'] ?? 0)));
        $width = max(0, min(4, (int) ($d['number_width'] ?? 0)));
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = mb_substr($prefix.str_pad((string) ($first + $i), $width, '0', STR_PAD_LEFT), 0, 20);
        }

        return $out;
    }
}
