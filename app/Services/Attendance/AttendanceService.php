<?php

namespace App\Services\Attendance;

use App\Models\AttendanceEvent;
use App\Models\AttendanceSession;
use App\Models\Order;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The single entry point for attendance. PIN clocking, a biometric Tool and
 * the ZKTeco plugin all call record() with a normalised event
 * (employee id, CLOCK_IN | CLOCK_OUT, timestamp, source), so the rest of the
 * system never cares where an event came from.
 */
class AttendanceService
{
    public const CLOCKED_IN = 'clocked_in';

    public const ALREADY_CLOCKED_IN = 'already_clocked_in';

    public const CLOCKED_OUT = 'clocked_out';

    public const NOT_CLOCKED_IN = 'not_clocked_in';

    public function activeSession(int $staffId): ?AttendanceSession
    {
        return AttendanceSession::where('staff_id', $staffId)->whereNull('clock_out_at')->first();
    }

    public function hasActiveSession(int $staffId): bool
    {
        return $this->activeSession($staffId) !== null;
    }

    public function openOrdersCount(int $staffId): int
    {
        return Order::where('waiter_id', $staffId)->whereIn('status', Order::LIVE)->count();
    }

    /**
     * @param  array<string, mixed>  $meta  source-specific detail (device id, raw payload id, ...)
     * @return array{result: string, session: ?AttendanceSession}
     */
    public function record(int $staffId, string $event, string $source = 'PIN', ?CarbonInterface $at = null, array $meta = []): array
    {
        return match ($event) {
            AttendanceEvent::CLOCK_IN => $this->clockIn($staffId, $source, $at ?? now(), $meta),
            AttendanceEvent::CLOCK_OUT => $this->clockOut($staffId, $source, $at ?? now(), $meta),
            default => throw new \InvalidArgumentException("Unknown attendance event [{$event}]."),
        };
    }

    private function clockIn(int $staffId, string $source, CarbonInterface $at, array $meta): array
    {
        try {
            $outcome = DB::transaction(function () use ($staffId, $source, $at, $meta) {
                $existing = $this->activeSession($staffId);
                if ($existing) {
                    return [self::ALREADY_CLOCKED_IN, $existing];
                }

                $session = AttendanceSession::create([
                    'uuid' => (string) Str::uuid(),
                    'staff_id' => $staffId,
                    'clock_in_at' => $at,
                    'clock_in_source' => $source,
                    'active_staff_id' => $staffId,
                ]);
                $this->event($session, AttendanceEvent::CLOCK_IN, $at, $source, $meta);

                return [self::CLOCKED_IN, $session];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request opened the session first; report it, never duplicate.
            return ['result' => self::ALREADY_CLOCKED_IN, 'session' => $this->activeSession($staffId)];
        }

        [$result, $session] = $outcome;

        if ($result === self::CLOCKED_IN) {
            AuditLogger::log(AuditEvents::ATTENDANCE_CLOCK_IN, null, [
                'attendance_session_id' => $session->id, 'source' => $source,
            ], null, $staffId);
        }

        return ['result' => $result, 'session' => $session];
    }

    private function clockOut(int $staffId, string $source, CarbonInterface $at, array $meta): array
    {
        $session = DB::transaction(function () use ($staffId, $source, $at, $meta) {
            $session = AttendanceSession::where('staff_id', $staffId)
                ->whereNull('clock_out_at')->lockForUpdate()->first();
            if (! $session) {
                return null;
            }

            $out = $at->lt($session->clock_in_at) ? $session->clock_in_at : $at;
            $session->update([
                'clock_out_at' => $out,
                'clock_out_source' => $source,
                'active_staff_id' => null,
            ]);
            $this->event($session, AttendanceEvent::CLOCK_OUT, $out, $source, $meta);

            return $session;
        });

        if (! $session) {
            return ['result' => self::NOT_CLOCKED_IN, 'session' => null];
        }

        app(\App\Services\Till\TillService::class)->releaseCashier($staffId);

        AuditLogger::log(AuditEvents::ATTENDANCE_CLOCK_OUT, null, [
            'attendance_session_id' => $session->id, 'source' => $source,
        ], null, $staffId);

        \Illuminate\Support\Facades\DB::table('attendance_breaks')->where('staff_id', $staffId)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]);

        // Clock-out ends the POS session. Deleting the rows is immediate; for
        // other session drivers the EnsureActiveAttendance middleware rejects
        // the next request instead.
        if ($this->invalidatePosSessions($staffId) > 0) {
            AuditLogger::log(AuditEvents::POS_SESSION_ENDED, null, [
                'reason' => 'clock_out', 'attendance_session_id' => $session->id,
            ], null, $staffId);
        }

        return ['result' => self::CLOCKED_OUT, 'session' => $session->fresh()];
    }

    private function event(AttendanceSession $session, string $event, CarbonInterface $at, string $source, array $meta): void
    {
        AttendanceEvent::create([
            'uuid' => (string) Str::uuid(),
            'staff_id' => $session->staff_id,
            'session_id' => $session->id,
            'event' => $event,
            'occurred_at' => $at,
            'source' => $source,
            'meta' => $meta ?: null,
        ]);
    }

    /** Removes the employee's stored POS sessions (database driver). Returns rows removed. */
    public function invalidatePosSessions(int $staffId): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $staffId)
            ->delete();
    }
}
