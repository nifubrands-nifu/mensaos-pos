<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Device extends Model
{
    public const TYPES = ['printer' => 'Printer', 'cash_drawer' => 'Cash drawer', 'scanner' => 'Barcode scanner', 'scale' => 'Scale',
        'display' => 'Display', 'payment_terminal' => 'Payment terminal', 'biometric' => 'Biometric reader'];

    protected $fillable = ['name', 'type', 'driver', 'host', 'port', 'serial', 'settings', 'enabled', 'status', 'status_message', 'last_seen_at', 'last_checked_at', 'heartbeat_token', 'external_code', 'terminal_code'];

    protected $hidden = ['heartbeat_token'];

    protected static function booted(): void
    {
        // The Back Office hears when a device goes online or offline (the status only, never a new package).
        static::saved(function (self $d) {
            if ($d->wasChanged('status') && $d->external_code) {
                \App\Services\Sync\DeviceSync::status($d);
            }
        });
    }

    protected function casts(): array
    {
        return ['settings' => 'array', 'enabled' => 'boolean', 'last_seen_at' => 'datetime', 'last_checked_at' => 'datetime'];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return ($this->settings[$key] ?? null) ?? $default;
    }
}
