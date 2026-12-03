<?php

namespace App\Services\Hub;

use App\Services\Sync\SyncState;
use App\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * First-run setup of a primary POS. The cloud address and the one-time activation code from the Back Office are
 * exchanged for the site token, which is kept in the local database (sync_kv 'install') and laid over config('pos.sync')
 * on every request. They win over .env: setup is the way to connect, .env is only a fallback for a till that was never set up.
 */
final class Install
{
    public static function state(): ?array
    {
        $v = SyncState::get('install');

        return is_array($v) && ! empty($v['token']) ? $v : null;
    }

    public static function applyToRuntime(): void
    {
        try {
            $s = self::state();
        } catch (Throwable) {
            return;                                           // tables not migrated yet (first boot)
        }
        if (! $s) {
            return;
        }
        // What was entered at setup (sync code, or sign-in) is the till's own connection and wins over .env, so a stale or wrong
        // POS_SYNC_* value can no longer keep the till stuck on "waiting". .env only matters for a till that was never set up.
        foreach (['url' => 'cloud_url', 'token' => 'token', 'terminal' => 'terminal'] as $cfg => $key) {
            if (! empty($s[$key])) {
                config(['pos.sync.'.$cfg => $s[$key]]);
            }
        }
    }

    /** @return array<string, mixed> safe to show: never the token */
    public static function status(): array
    {
        $s = self::state();

        return ['activated' => (bool) $s, 'configured' => (bool) $s || \App\Services\Sync\Journal::enabled(), 'default_cloud_url' => (string) config('pos.setup_default_url', 'http://localhost:8000'), 'cloud_locked' => (bool) config('pos.cloud_locked'), 'role' => $s['role'] ?? config('pos.hub.role'), 'site' => $s['site'] ?? null, 'cloud_url' => $s['cloud_url'] ?? null, 'terminal' => $s['terminal'] ?? config('pos.sync.terminal'), 'activated_at' => $s['activated_at'] ?? null,
            'epoch' => Replica::epoch(), 'fenced' => (bool) SyncState::get('fenced', false), 'backup_url' => SyncState::get('hub_backup_url')];
    }

    public static function cloudUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if (! preg_match('#^https?://[A-Za-z0-9.-]+(:\d{2,5})?$#', $url)) {
            throw new ApiException('The cloud address must look like https://yourrestaurant.example.com', 'BAD_VALUE', 422);
        }
        $host = parse_url($url, PHP_URL_HOST);
        $local = $host === 'localhost' || preg_match('/^(127\.|10\.|192\.168\.)/', (string) $host);
        if (str_starts_with($url, 'http://') && ! $local && ! config('pos.hub.allow_http_cloud')) {
            throw new ApiException('The cloud address must use https.', 'BAD_VALUE', 422);
        }

        return $url;
    }

    /**
     * First-run setup with the Back Office sign-in (e.g. the default Admin) instead of a one-time code.
     *
     * @return array<string, mixed>
     */
    public static function connect(string $cloudUrl, string $username, string $password, string $terminal, ?string $siteCode = null): array
    {
        $cloudUrl = self::cloudUrl($cloudUrl);
        try {
            $res = Http::acceptJson()->timeout(15)->post($cloudUrl.'/api/v1/connect', ['username' => $username, 'password' => $password, 'terminal' => $terminal, 'site_code' => $siteCode ?: null, 'app_version' => (string) config('pos.sync.app_version')]);
        } catch (ConnectionException) {
            throw new ApiException(self::unreachable($cloudUrl), 'CLOUD_UNREACHABLE', 502);
        }
        if (! $res->ok() || ! $res->json('ok') || ! $res->json('token')) {
            throw new ApiException((string) ($res->json('error') ?: 'The server refused the connection (status '.$res->status().').'), (string) ($res->json('code') ?: 'CONNECT_FAILED'), $res->status() >= 500 ? 502 : 422);
        }

        return self::store($cloudUrl, $res->json(), $terminal);
    }

    /** @param array<string, mixed> $json @return array<string, mixed> */
    private static function store(string $cloudUrl, array $json, string $terminal): array
    {
        $state = ['cloud_url' => $cloudUrl, 'token' => (string) $json['token'], 'terminal' => (string) ($json['terminal'] ?? '') ?: $terminal, 'role' => 'primary', 'site' => $json['site'] ?? null, 'activated_at' => now()->toIso8601String()];
        SyncState::put('install', $state);
        self::applyToRuntime();
        self::firstSync();

        return self::status();
    }

    /** Master data (menu, prices, tax, staff, floor) comes from the Back Office, so a freshly connected till pulls it at once instead of waiting for the next minute. */
    private static function firstSync(): void
    {
        try {
            app(\App\Services\Sync\SyncService::class)->run(true, true);
        } catch (Throwable $e) {
            report($e);                                       // the scheduler tries again in a minute
        }
    }

    /** The sync code the Back Office hands out: MOS1-<base64url JSON {u: address, c: one-time key, s: site}>. @return array{url: string, code: string, site: ?string}|null */
    public static function parseSyncCode(string $text): ?array
    {
        $t = preg_replace('/\s+/', '', trim($text));
        if (! str_starts_with(strtoupper($t), 'MOS1-')) {
            return null;
        }
        $json = base64_decode(strtr(substr($t, 5), '-_', '+/'), true);
        $d = $json ? json_decode($json, true) : null;
        if (! is_array($d) || empty($d['u']) || empty($d['c'])) {
            throw new ApiException('That sync code is damaged. Copy it again from Back Office, Sites, Sync code.', 'BAD_SYNC_CODE', 422);
        }

        return ['url' => (string) $d['u'], 'code' => (string) $d['c'], 'site' => isset($d['s']) ? (string) $d['s'] : null];
    }

    /** @return array<string, mixed> */
    public static function activate(?string $cloudUrl, string $code, string $terminal): array
    {
        if ($parsed = self::parseSyncCode($code)) {                       // a sync code carries the address, nothing else to type
            $cloudUrl = $parsed['url'];
            $code = $parsed['code'];
        }
        if (! $cloudUrl) {
            throw new ApiException('Enter the server address, or paste the sync code from the Back Office.', 'BAD_VALUE', 422);
        }
        $cloudUrl = self::cloudUrl($cloudUrl);
        try {
            $res = Http::acceptJson()->timeout(15)->post($cloudUrl.'/api/v1/activate', ['code' => $code, 'terminal' => $terminal, 'app_version' => (string) config('pos.sync.app_version')]);
        } catch (ConnectionException) {
            throw new ApiException(self::unreachable($cloudUrl), 'CLOUD_UNREACHABLE', 502);
        }
        if (! $res->ok() || ! $res->json('ok') || ! $res->json('token')) {
            throw new ApiException((string) ($res->json('error') ?: 'The cloud refused the activation (status '.$res->status().').'), (string) ($res->json('code') ?: 'ACTIVATION_FAILED'), $res->status() >= 500 ? 502 : 422);
        }

        return self::store($cloudUrl, $res->json(), $terminal);
    }

    private static function unreachable(string $url): string
    {
        return 'This till cannot reach '.$url.'. Check that the address is right (including the port), that the Back Office is running, and that this computer is online.';
    }

    /**
     * Says in plain words why a connected till is not syncing: what the till can reach, whether the Back Office accepts its key, and what it answered.
     *
     * @return array{ok: bool, step: string, message: string, detail?: string}
     */
    public static function diagnose(): array
    {
        $url = rtrim((string) config('pos.sync.url'), '/');
        $token = (string) config('pos.sync.token');
        if ($url === '' || $token === '') {
            return ['ok' => false, 'step' => 'setup', 'message' => 'This till is not connected yet. Paste the sync code from the Back Office (Sites, Sync code).'];
        }
        try {
            $up = Http::timeout(8)->get($url.'/up');
        } catch (ConnectionException $e) {
            $tls = stripos($e->getMessage(), 'ssl') !== false || stripos($e->getMessage(), 'certificate') !== false;

            return ['ok' => false, 'step' => 'reach', 'message' => $tls ? 'The Back Office certificate is not trusted by this computer.' : self::unreachable($url), 'detail' => mb_substr($e->getMessage(), 0, 200)];
        }
        if ($up->status() >= 500 || $up->status() === 404) {
            return ['ok' => false, 'step' => 'reach', 'message' => 'The address answers, but it is not a working Back Office (status '.$up->status().'). Check the address and port.'];
        }
        try {
            $r = Http::timeout(10)->withToken($token)->acceptJson()->withHeaders(['X-Primary-Epoch' => (string) Replica::epoch()])->get($url.'/api/v1/sync/config', ['have' => 0, 'terminal' => (string) config('pos.sync.terminal')]);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'step' => 'auth', 'message' => self::unreachable($url)];
        }
        $code = (string) $r->json('code');
        if ($r->ok()) {
            return ['ok' => true, 'step' => 'ok', 'message' => 'Connected. The Back Office accepts this till.'];
        }
        $why = ['UNAUTHENTICATED' => 'The Back Office does not accept this till\'s key (it was replaced or is wrong). Get a new sync code (Sites, Sync code) and connect again.',
            'SITE_INACTIVE' => 'This site is switched off in the Back Office. Switch it on under Sites.',
            'STALE_PRIMARY' => 'Another till took over as this restaurant\'s main till, so this one no longer syncs.'][$code] ?? ('The Back Office answered '.$r->status().' '.($r->json('error') ?: 'and refused.'));

        return ['ok' => false, 'step' => 'auth', 'message' => $why];
    }
}
