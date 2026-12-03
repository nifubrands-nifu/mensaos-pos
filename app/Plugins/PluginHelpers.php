<?php

namespace App\Plugins;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Shared by the abstract plugin bases. Needs $config (decrypted settings) and $pluginId on the class. */
trait PluginHelpers
{
    protected function cfg(string $key, mixed $default = null): mixed
    {
        $v = $this->config[$key] ?? null;

        return $v === null || $v === '' ? $default : $v;
    }

    /** An HTTP client with a sane timeout. Plugins must never hang the register. */
    protected function http(): PendingRequest
    {
        return Http::timeout(20)->connectTimeout(8)->acceptJson();
    }

    /** Caches a token for slightly less than its lifetime, per plugin and settings. */
    protected function cachedToken(string $name, int $ttlSeconds, \Closure $fetch): ?string
    {
        $key = 'plugin-token:'.$this->pluginId.':'.$name.':'.substr(sha1(json_encode($this->config)), 0, 12);
        $token = Cache::get($key);
        if (! $token) {
            $token = $fetch();
            $token && Cache::put($key, $token, max(30, $ttlSeconds));
        }

        return $token;
    }
}
