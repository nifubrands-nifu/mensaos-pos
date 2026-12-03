<?php

namespace App\Services\Loyalty;

/** Same code as the Back Office and the guest's app: HMAC-SHA256 of the 5-minute window, dynamic truncation, 8 digits. */
final class OfflinePass
{
    public const STEP = 300;

    public static function code(string $secret, ?int $at = null): string
    {
        $raw = base64_decode(strtr($secret, '-_', '+/').str_repeat('=', (4 - strlen($secret) % 4) % 4), true) ?: '';
        $h = hash_hmac('sha256', pack('J', intdiv($at ?? time(), self::STEP)), $raw, true);
        $o = ord($h[31]) & 0x0f;
        $n = unpack('N', substr($h, $o, 4))[1] & 0x7fffffff;

        return str_pad((string) ($n % 100000000), 8, '0', STR_PAD_LEFT);
    }

    /** @return int|null the window that matched (now, one before or one after) */
    public static function verify(string $secret, string $code, ?int $at = null): ?int
    {
        $at ??= time();
        $code = preg_replace('/\D+/', '', $code) ?? '';
        foreach ([0, -1, 1] as $d) {
            if (hash_equals(self::code($secret, $at + $d * self::STEP), $code)) {
                return intdiv($at, self::STEP) + $d;
            }
        }

        return null;
    }
}
