<?php

namespace App\Plugins\Contracts;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A plugin that feeds clock-in/out events from a device (a ZKTeco reader, say) into the attendance service.
 *
 * The device calls the POS on /api/devices/push/{plugin}/{path}. The plugin speaks the device's protocol and, for
 * each event it understands, calls $record(deviceSerial, devicePin, 'clock_in'|'clock_out', timestamp, meta).
 * The core decides who the pin belongs to and what happens; PIN attendance never depends on this plugin.
 */
interface AttendanceSource
{
    /**
     * @param  \Closure(string $serial, string $devicePin, string $event, \DateTimeInterface $at, array $meta): string  $record
     *                                                                                                                      returns 'recorded', 'duplicate', 'unknown_user', 'unknown_device' or an attendance outcome
     * @param  \Closure(string $serial): bool  $knownDevice  whether a registered, enabled reader has this serial number
     */
    public function handle(Request $request, string $path, \Closure $record, \Closure $knownDevice): Response;

    /** @return array{ok: bool, message: string} */
    public function test(): array;

    /** @param array<string, mixed> $input @return array{ok: bool, message: string, config?: array<string, mixed>} */
    public function action(string $id, array $input = []): array;
}
