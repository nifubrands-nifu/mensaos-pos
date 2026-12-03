<?php

namespace App\Services\Sync;

use App\Models\Catalog\ProductionPlace;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\PrinterRoute;
use Illuminate\Support\Str;

/**
 * Devices and printer routing go to the Back Office when they are made or changed here, so the Back Office manages them and the site's other tills
 * receive them. Changes that arrive FROM the Back Office are applied with announcing switched off, so nothing bounces back.
 */
class DeviceSync
{
    private static bool $muted = false;

    /** Runs a callback with announcing off. */
    public static function quietly(\Closure $f): mixed
    {
        $was = self::$muted;
        self::$muted = true;
        try {
            return $f();
        } finally {
            self::$muted = $was;
        }
    }

    /** The code a device has in the Back Office; made on first use. */
    public static function codeOf(Device $d): string
    {
        if (! $d->external_code) {
            $d->forceFill(['external_code' => 'DEV-'.strtoupper(Str::random(6))])->saveQuietly();
        }

        return $d->external_code;
    }

    /** @return array<string, mixed> */
    public static function payload(Device $d): array
    {
        return [
            'code' => self::codeOf($d), 'name' => $d->name, 'type' => $d->type, 'driver' => $d->driver, 'host' => $d->host, 'port' => $d->port, 'serial' => $d->serial,
            'enabled' => (bool) $d->enabled, 'settings' => (array) $d->settings, 'terminal' => $d->terminal_code,
            'roles' => DeviceAssignment::where('device_id', $d->id)->pluck('role')->values()->all(),
        ];
    }

    private static function event(string $type, string $key, array $payload): void
    {
        Journal::record($type, $type.':'.$key.':'.now()->format('YmdHisu'), now(), $payload);
    }

    public static function announce(Device $d): void
    {
        self::$muted || self::event('device.upserted', self::codeOf($d), self::payload($d));
    }

    public static function announceRemoved(string $code): void
    {
        self::$muted || self::event('device.removed', $code, ['code' => $code]);
    }

    /** A device's status changed (online, offline). Only the status is sent, and never for a device the Back Office does not know. */
    public static function status(Device $d): void
    {
        $d->external_code && self::event('device.status', $d->external_code, ['code' => $d->external_code, 'status' => $d->status, 'message' => $d->status_message]);
    }

    /** What is routed for a target (place:{id}, kitchen, receipt), in the Back Office's terms. */
    public static function announceRoute(string $target): void
    {
        if (self::$muted) {
            return;
        }
        $kind = str_starts_with($target, 'place:') ? 'place' : $target;
        $place = null;
        if ($kind === 'place') {
            $p = ProductionPlace::find((int) substr($target, 6));
            $place = $p ? ($p->external_code ?: null) : null;
            if (! $place) {
                return;   // a place that only exists on this till is not known to the Back Office
            }
        }
        $routes = PrinterRoute::where('target', $target)->orderBy('id')->get();
        $code = fn (?int $id) => $id && ($d = Device::find($id)) ? self::codeOf($d) : null;
        self::event('route.saved', $target, [
            'target' => $kind, 'place' => $place, 'printer' => $code($routes->firstWhere('mode', 'primary')?->device_id),
            'duplicates' => $routes->where('mode', 'duplicate')->map(fn ($r) => $code((int) $r->device_id))->filter()->values()->all(), 'backup' => $code($routes->firstWhere('mode', 'backup')?->device_id),
        ]);
    }

    /** Once per install, and again after "Force sync": tells the Back Office about every device and routing that already exists here. */
    public static function announceAll(): void
    {
        foreach (Device::orderBy('id')->get() as $d) {
            self::announce($d);
        }
        $targets = PrinterRoute::distinct()->pluck('target');
        foreach ($targets as $t) {
            self::announceRoute((string) $t);
        }
    }

    public static function announceAllOnce(): void
    {
        if (! SyncState::get('devices_announced')) {
            self::announceAll();
            SyncState::put('devices_announced', now()->toIso8601String());
        }
    }
}
