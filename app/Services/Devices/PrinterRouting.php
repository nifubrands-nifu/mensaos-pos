<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\PrintJob;
use App\Models\PrinterRoute;

/**
 * Which printers a job goes to. Optional everywhere: with nothing set up the old single-printer roles work unchanged.
 *
 *   kitchen tickets   the production place's printer (set here), else the default Kitchen printer role
 *   receipts, bills   the Receipt printer role
 *   duplicates        extra printers that print a copy of every ticket/receipt of that target
 *   backup            used only when the main printer fails; prints in its place
 */
class PrinterRouting
{
    public const MODES = ['primary', 'duplicate', 'backup'];

    public function __construct(private readonly DeviceService $devices) {}

    /** The routing target of a job: place:{id}, kitchen or receipt. */
    public static function targetOf(PrintJob $job): string
    {
        if (in_array($job->kind, ['kitchen', 'kitchen_cancel'], true)) {
            $place = (int) (((array) $job->payload)['place_id'] ?? 0);

            return $place > 0 ? 'place:'.$place : 'kitchen';
        }

        return 'receipt';
    }

    /** @return array{main: ?Device, duplicates: list<Device>, backup: ?Device} */
    public function forJob(PrintJob $job, string $role): array
    {
        $target = self::targetOf($job);
        $routes = PrinterRoute::where('target', $target)->orderBy('id')->get();
        // A place without its own printer uses the default kitchen printer (and that target's duplicates and backup).
        if ($target !== 'kitchen' && str_starts_with($target, 'place:') && ! $routes->contains('mode', 'primary')) {
            $routes = PrinterRoute::where('target', 'kitchen')->orderBy('id')->get()->merge($routes->whereIn('mode', ['duplicate', 'backup']));
        }
        $live = fn (?int $id) => $id ? Device::where('enabled', true)->find($id) : null;
        $main = $live($routes->firstWhere('mode', 'primary')?->device_id);
        $main ??= $this->devices->forRole($role);   // nothing routed: the single Kitchen / Receipt printer role, as before
        $dups = [];
        foreach ($routes->where('mode', 'duplicate') as $r) {
            ($d = $live($r->device_id)) && (! $main || $d->id !== $main->id) && $dups[$d->id] = $d;
        }
        $backup = $live($routes->firstWhere('mode', 'backup')?->device_id);
        if ($backup && $main && $backup->id === $main->id) {
            $backup = null;
        }

        return ['main' => $main, 'duplicates' => array_values($dups), 'backup' => $backup];
    }

    /** What is set for one target, for the Tools screen. @return array{primary: ?int, duplicates: list<int>, backup: ?int} */
    public static function describe(string $target): array
    {
        $r = PrinterRoute::where('target', $target)->orderBy('id')->get();

        return ['primary' => $r->firstWhere('mode', 'primary')?->device_id, 'duplicates' => $r->where('mode', 'duplicate')->pluck('device_id')->map(fn ($i) => (int) $i)->values()->all(), 'backup' => $r->firstWhere('mode', 'backup')?->device_id];
    }

    /** Replaces everything set for a target. @param list<int> $duplicates */
    public static function save(string $target, ?int $primary, array $duplicates, ?int $backup, bool $announce = true): void
    {
        PrinterRoute::where('target', $target)->delete();
        $primary && PrinterRoute::create(['target' => $target, 'device_id' => $primary, 'mode' => 'primary']);
        foreach (array_values(array_unique(array_filter(array_map('intval', $duplicates)))) as $d) {
            if ($d !== $primary) {
                PrinterRoute::create(['target' => $target, 'device_id' => $d, 'mode' => 'duplicate']);
            }
        }
        $backup && $backup !== $primary && PrinterRoute::create(['target' => $target, 'device_id' => $backup, 'mode' => 'backup']);
        $announce && \App\Services\Sync\DeviceSync::announceRoute($target);
    }
}
