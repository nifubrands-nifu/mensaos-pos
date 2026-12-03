<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** An installed plugin. Config is stored encrypted as one JSON blob; use config()/setConfig(). */
class Plugin extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'name', 'version', 'type', 'enabled', 'config', 'health', 'health_message', 'health_checked_at', 'manifest', 'installed_at'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'manifest' => 'array', 'health_checked_at' => 'datetime', 'installed_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        if (! $this->config) {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($this->config), true) ?: [];
        } catch (\Throwable) {
            return [];   // an unreadable blob (APP_KEY changed) reads as unconfigured, never as an error page
        }
    }

    /** @param array<string, mixed> $config */
    public function setConfig(array $config): void
    {
        $this->config = Crypt::encryptString(json_encode($config));
    }
}
