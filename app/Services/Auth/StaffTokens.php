<?php

namespace App\Services\Auth;

use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Bearer tokens for the phone apps. A token is a staff member on one device for one attendance session. */
final class StaffTokens
{
    /** @return array{token: string, expires_at: string} */
    public static function issue(Staff $staff, int $attendanceSessionId, ?string $device, ?string $ip): array
    {
        $token = 'pt_'.Str::random(48);
        $expires = now()->addHours((int) config('pos.tokens.ttl_hours', 16));
        DB::table('staff_tokens')->insert(['staff_id' => $staff->id, 'token_hash' => hash('sha256', $token), 'device_name' => $device ? mb_substr($device, 0, 60) : null,
            'attendance_session_id' => $attendanceSessionId, 'last_ip' => $ip, 'last_used_at' => now(), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);

        return ['token' => $token, 'expires_at' => $expires->toIso8601String()];
    }

    public static function find(string $token): ?object
    {
        if (! str_starts_with($token, 'pt_')) {
            return null;
        }

        return DB::table('staff_tokens')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->where('expires_at', '>', now())->first();
    }

    public static function touch(object $row, ?string $ip): void
    {
        if (! $row->last_used_at || strtotime((string) $row->last_used_at) < time() - 60) {
            DB::table('staff_tokens')->where('id', $row->id)->update(['last_used_at' => now(), 'last_ip' => $ip]);
        }
    }

    public static function revoke(int $id): void
    {
        DB::table('staff_tokens')->where('id', $id)->update(['revoked_at' => now()]);
    }

    public static function revokeAllFor(int $staffId): int
    {
        return DB::table('staff_tokens')->where('staff_id', $staffId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }
}
