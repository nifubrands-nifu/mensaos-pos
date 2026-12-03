<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDeviceEvent;
use App\Models\AttendanceEvent;
use App\Models\Device;
use App\Models\Staff;
use App\Models\StaffDeviceId;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Where events from a reader (ZKTeco and the like) become attendance. The reader plugin only speaks the device's
 * protocol; this decides who the reader's enrolment number belongs to and hands a normalised event to the same
 * AttendanceService the PIN screen uses. Every event is kept, once, with what happened to it.
 */
class AttendanceFeed
{
    public function __construct(private readonly AttendanceService $attendance) {}

    public function knownDevice(string $serial): bool
    {
        return $serial !== '' && Device::where('serial', $serial)->where('enabled', true)->exists();
    }

    /** Marks the reader as seen. */
    public function seen(string $serial): void
    {
        Device::where('serial', $serial)->update(['status' => 'online', 'status_message' => null, 'last_seen_at' => now(), 'last_checked_at' => now()]);
    }

    /** @param array<string, mixed> $meta */
    public function ingest(string $pluginId, string $serial, string $devicePin, string $event, \DateTimeInterface $at, array $meta = []): string
    {
        if (! $this->knownDevice($serial)) {
            return 'unknown_device';
        }
        if (! in_array($event, [AttendanceEvent::CLOCK_IN, AttendanceEvent::CLOCK_OUT], true)) {
            return 'rejected';
        }
        $when = Carbon::instance($at);
        $this->seen($serial);

        $log = null;
        try {
            $log = AttendanceDeviceEvent::create(['plugin_id' => $pluginId, 'device_serial' => $serial, 'device_pin' => $devicePin, 'event' => $event, 'occurred_at' => $when, 'result' => 'received']);
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';   // the reader re-sent a record we already have
        }

        $map = StaffDeviceId::where('device_pin', $devicePin)->first();
        $staff = $map ? Staff::find($map->staff_id) : null;
        if (! $staff || ! $staff->is_active) {
            $log->update(['result' => 'unknown_user', 'staff_id' => $staff?->id]);

            return 'unknown_user';
        }
        $r = $this->attendance->record($staff->id, $event, 'ZKTECO', $when, $meta + ['device_serial' => $serial]);
        $result = (string) ($r['result'] ?? 'recorded');
        $log->update(['staff_id' => $staff->id, 'result' => substr($result, 0, 24)]);

        return $result;
    }
}
