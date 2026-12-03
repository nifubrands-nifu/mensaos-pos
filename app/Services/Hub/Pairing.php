<?php

namespace App\Services\Hub;


use App\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Connects tills, waiter phones and the other apps to this primary POS. A one-time code (QR) becomes a long device token. */
final class Pairing
{
    public const KINDS = ['terminal', 'waiter', 'stock', 'owner', 'backup', 'kitchen', 'clock', 'dispatch', 'board'];

    public static function newCode(string $kind, ?int $by): string
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new ApiException('Unknown device kind.', 'BAD_VALUE', 422);
        }
        DB::table('hub_pair_codes')->where('expires_at', '<', now()->subDay())->delete();
        $code = strtoupper(Str::random(8));
        DB::table('hub_pair_codes')->insert(['code_hash' => hash('sha256', $code), 'kind' => $kind, 'created_by' => $by, 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);

        return $code;
    }

    /** @return array{token: string, device: array<string, mixed>} */
    public static function redeem(string $code, string $name, ?string $ip): array
    {
        return DB::transaction(function () use ($code, $name, $ip) {
            $row = DB::table('hub_pair_codes')->where('code_hash', hash('sha256', strtoupper(trim($code))))->lockForUpdate()->first();
            if (! $row || $row->used_at) {
                throw new ApiException('That pairing code is not valid. Show a new one on the main till.', 'BAD_CODE', 422);
            }
            if (strtotime((string) $row->expires_at) < now()->getTimestamp()) {
                throw new ApiException('That pairing code has expired. Show a new one on the main till.', 'CODE_EXPIRED', 422);
            }
            DB::table('hub_pair_codes')->where('id', $row->id)->update(['used_at' => now()]);
            $token = 'dv_'.Str::random(40);
            $id = DB::table('hub_devices')->insertGetId(['name' => mb_substr(trim($name) ?: ucfirst($row->kind), 0, 60), 'kind' => $row->kind, 'token_hash' => hash('sha256', $token), 'last_ip' => $ip, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

            return ['token' => $token, 'device' => ['id' => $id, 'name' => $name, 'kind' => $row->kind]];
        });
    }

    public static function find(string $token): ?object
    {
        return $token === '' ? null : DB::table('hub_devices')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();
    }

    public static function touch(object $device, ?string $ip): void
    {
        // at most once a minute: phones poll
        if (! $device->last_seen_at || strtotime((string) $device->last_seen_at) < time() - 60 || $device->last_ip !== $ip) {
            DB::table('hub_devices')->where('id', $device->id)->update(['last_seen_at' => now(), 'last_ip' => $ip]);
        }
    }
}
