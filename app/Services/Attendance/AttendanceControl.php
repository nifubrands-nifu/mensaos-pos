<?php

namespace App\Services\Attendance;

use App\Exceptions\ApiException;
use App\Models\AttendanceSession;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Orders\Authorization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a manager does with attendance (Control and Change Attendance): see the day, accept the hours under a rule,
 * force a clock-out, add, edit or delete an attendance, and run the report. Every action checks a right defined in the
 * Back Office; the forced clock-out and manual add can be confirmed by the PIN of someone who holds ATTENDANCE_FORCE.
 * Nothing is rewritten silently: edits keep the original in attendance_adjustments, deletes are voids.
 */
class AttendanceControl
{
    public const RULES = ['schedule' => 'On schedule', 'time' => 'By time', 'none' => 'Do not accept'];

    public function __construct(private readonly AttendanceService $attendance) {}

    private function need(Staff $s, string $code): void
    {
        if (! $s->hasPermission($code)) {
            throw new ApiException("You don't have permission to do that ($code).", 'FORBIDDEN', 403, ['required' => [$code]]);
        }
    }

    public static function maxShiftMinutes(): int
    {
        return (int) config('pos.attendance.max_shift_hours', 16) * 60;
    }

    // ---------------------------------------------------------------- the day

    /** @return array<string, mixed> */
    public function day(Staff $by, string $date, array $filter = []): array
    {
        $this->need($by, 'ATTENDANCE_VIEW');
        $d = Carbon::parse($date)->startOfDay();
        $end = $d->copy()->endOfDay();
        $sessions = AttendanceSession::where('clock_in_at', '<=', $end)->where(fn ($q) => $q->whereNull('clock_out_at')->orWhere('clock_out_at', '>=', $d))->orderBy('clock_in_at')->get()->groupBy('staff_id');
        $sched = DB::table('attendance_schedules')->where('work_date', $d->toDateString())->orderBy('starts_at')->get()->groupBy('staff_id');
        $rows = [];
        foreach (Staff::where('is_active', true)->orderBy('name')->get() as $st) {
            $ss = $sessions[$st->id] ?? collect();
            $sc = $sched[$st->id] ?? collect();
            if ($ss->isEmpty() && $sc->isEmpty() && empty($filter['everyone'])) {
                continue;
            }
            $open = $ss->contains(fn ($s) => $s->clock_out_at === null);
            if (($filter['attendance'] ?? 'all') === 'open' && ! $open) {
                continue;
            }
            if (($filter['attendance'] ?? 'all') === 'closed' && ($open || $ss->isEmpty())) {
                continue;
            }
            if (! empty($filter['position']) && $st->role !== $filter['position']) {
                continue;
            }
            $credited = (int) $ss->sum(fn ($s) => (int) ($s->accepted_minutes ?? 0));
            $notes = $this->notes($ss, $sc, $d);
            $rows[] = [
                'staff_id' => $st->id, 'name' => $st->name, 'position' => $st->role,
                'attendances' => $ss->map(fn ($s) => [
                    'id' => $s->id, 'in' => $s->clock_in_at->toIso8601String(), 'out' => $s->clock_out_at?->toIso8601String(), 'open' => $s->clock_out_at === null, 'manual' => (bool) $s->is_manual,
                    'accepted_in' => $s->accepted_in_at?->toIso8601String(), 'accepted_out' => $s->accepted_out_at?->toIso8601String(), 'rule' => $s->accept_rule, 'minutes' => $s->accepted_minutes, 'note' => $s->note,
                    'beyond_day' => $s->clock_in_at->lt($d) || ($s->clock_out_at && $s->clock_out_at->gt($end)),
                ])->values(),
                'schedule' => $sc->map(fn ($x) => ['in' => Carbon::parse($x->starts_at)->format('H:i'), 'out' => Carbon::parse($x->ends_at)->format('H:i')])->values(),
                'worked_minutes' => (int) $ss->sum(fn ($s) => $s->clock_in_at->diffInMinutes($s->clock_out_at ?? now())),
                'credited_minutes' => $credited, 'notes' => $notes, 'open' => $open, 'accepted' => $ss->isNotEmpty() && $ss->every(fn ($s) => $s->accept_rule !== null),
                'problem' => $notes !== [],
            ];
        }

        return ['date' => $d->toDateString(), 'rows' => $rows, 'positions' => Staff::where('is_active', true)->distinct()->pluck('role')->filter()->values(),
            'can' => ['edit' => $by->hasPermission('ATTENDANCE_EDIT'), 'force' => $by->hasPermission('ATTENDANCE_FORCE'), 'report' => $by->hasPermission('ATTENDANCE_REPORT')],
            'rules' => self::RULES];
    }

    /** @return list<string> */
    private function notes($ss, $sc, Carbon $day): array
    {
        $n = [];
        if ($ss->isEmpty() && $sc->isNotEmpty() && $day->lt(now()->startOfDay())) {
            $n[] = 'No-show';
        }
        if ($ss->isNotEmpty() && $sc->isEmpty()) {
            $n[] = 'Out of schedule';
        }
        if ($ss->isNotEmpty() && $sc->isNotEmpty()) {
            $first = $ss->first();
            $plan = Carbon::parse($sc->first()->starts_at);
            if ($first->clock_in_at->gt($plan->copy()->addMinutes(5))) {
                $n[] = 'Late clock-in ('.$plan->diffInMinutes($first->clock_in_at).' min)';
            }
            $last = $ss->last();
            $planEnd = Carbon::parse($sc->last()->ends_at);
            if ($last->clock_out_at && $last->clock_out_at->lt($planEnd->copy()->subMinutes(5))) {
                $n[] = 'Early clock-out';
            }
            if ($last->clock_out_at && $last->clock_out_at->gt($planEnd->copy()->addMinutes(30))) {
                $n[] = 'Overtime';
            }
        }

        return $n;
    }

    // ---------------------------------------------------------------- accept

    /** Accepts one attendance under a rule: on schedule (only the part inside a scheduled shift), by time (all of it) or not at all. */
    public function accept(Staff $by, int $sessionId, string $rule): AttendanceSession
    {
        $this->need($by, 'ATTENDANCE_EDIT');
        if (! isset(self::RULES[$rule])) {
            throw new ApiException('Choose how the hours are accepted.', 'BAD_VALUE', 422);
        }

        return DB::transaction(function () use ($by, $sessionId, $rule) {
            $s = AttendanceSession::lockForUpdate()->find($sessionId) ?? throw new ApiException('That attendance was not found.', 'NOT_FOUND', 404);
            if ($s->clock_out_at === null) {
                throw new ApiException('This person has not clocked out. Close the open attendance first, then accept it.', 'OPEN_ATTENDANCE', 409);
            }
            $mins = 0;
            $ain = $aout = null;
            if ($rule === 'time') {
                $ain = $s->clock_in_at;
                $aout = $s->clock_out_at;
                $mins = $this->minutes($ain, $aout, $s->id);
            } elseif ($rule === 'schedule') {
                $shifts = DB::table('attendance_schedules')->where('staff_id', $s->staff_id)->whereDate('work_date', '>=', $s->clock_in_at->copy()->subDay()->toDateString())->whereDate('work_date', '<=', $s->clock_out_at->toDateString())->get();
                foreach ($shifts as $sh) {
                    $a = Carbon::parse($sh->starts_at)->max($s->clock_in_at);
                    $b = Carbon::parse($sh->ends_at)->min($s->clock_out_at);
                    if ($b->gt($a)) {
                        $mins += $a->diffInMinutes($b);
                        $ain = $ain ? $ain->min($a) : $a;
                        $aout = $aout ? $aout->max($b) : $b;
                    }
                }
                $mins = max(0, $mins - $this->breakMinutes($s->id));
            }
            $max = self::maxShiftMinutes();
            $others = (int) AttendanceSession::where('staff_id', $s->staff_id)->where('id', '!=', $s->id)->whereDate('clock_in_at', $s->clock_in_at->toDateString())->sum('accepted_minutes');
            if ($mins > $max || $mins + $others > $max) {
                throw new ApiException('That is more than the '.($max / 60).' hours allowed in a working day. Edit the attendance first.', 'OVER_MAX_HOURS', 422);
            }
            $s->forceFill(['accept_rule' => $rule, 'accepted_in_at' => $ain, 'accepted_out_at' => $aout, 'accepted_minutes' => $rule === 'none' ? 0 : $mins, 'accepted_by_staff_id' => $by->id, 'accepted_at' => now()])->save();
            AuditLogger::log('attendance_accepted', null, ['attendance_session_id' => $s->id, 'rule' => $rule, 'minutes' => $s->accepted_minutes], null, $by->id);

            return $s;
        });
    }

    private function breakMinutes(int $sessionId): int
    {
        return (int) DB::table('attendance_breaks')->where('session_id', $sessionId)->get()->sum(fn ($b) => Carbon::parse($b->started_at)->diffInMinutes($b->ended_at ? Carbon::parse($b->ended_at) : now()));
    }

    private function minutes(Carbon $a, Carbon $b, int $sessionId): int
    {
        return max(0, (int) $a->diffInMinutes($b) - $this->breakMinutes($sessionId));
    }

    // ---------------------------------------------------------------- force, add, edit, delete

    /** Closes an attendance somebody forgot to close. The clock-out time is now. */
    public function forceClose(Staff $by, int $staffId, ?string $pin = null): AttendanceSession
    {
        $approver = app(Authorization::class)->require($by, ['ATTENDANCE_FORCE'], $pin, 'force clock-out');
        $open = AttendanceSession::where('staff_id', $staffId)->whereNull('clock_out_at')->first() ?? throw new ApiException('That person has no open attendance.', 'NOT_CLOCKED_IN', 409);
        $this->attendance->record($staffId, 'CLOCK_OUT', 'MANAGER', now(), ['forced_by' => $by->id, 'approved_by' => $approver?->id]);
        $s = $open->fresh();
        $s->forceFill(['note' => 'Forced clock-out'])->save();
        AuditLogger::log('attendance_forced_out', null, ['attendance_session_id' => $s->id, 'staff_id' => $staffId], $approver?->id, $by->id);

        return $s;
    }

    public function add(Staff $by, int $staffId, string $start, string $end, ?string $comment, ?string $pin = null): AttendanceSession
    {
        $approver = app(Authorization::class)->require($by, ['ATTENDANCE_FORCE'], $pin, 'add attendance');
        $a = Carbon::parse($start);
        $b = Carbon::parse($end);
        $this->checkSpan($a, $b);
        $staff = Staff::where('is_active', true)->find($staffId) ?? throw new ApiException('That employee was not found.', 'NOT_FOUND', 404);
        $this->noOverlap($staff->id, $a, $b, null);

        $s = AttendanceSession::create(['uuid' => (string) Str::uuid(), 'staff_id' => $staff->id, 'clock_in_at' => $a, 'clock_out_at' => $b, 'clock_in_source' => 'MANAGER', 'clock_out_source' => 'MANAGER', 'active_staff_id' => null, 'is_manual' => true, 'note' => $comment ? mb_substr($comment, 0, 255) : 'Added by a manager']);
        AuditLogger::log('attendance_added', null, ['attendance_session_id' => $s->id, 'staff_id' => $staff->id, 'from' => $a->toDateTimeString(), 'to' => $b->toDateTimeString()], $approver?->id, $by->id);

        return $s;
    }

    public function edit(Staff $by, int $sessionId, string $start, ?string $end, string $reason): AttendanceSession
    {
        $this->need($by, 'ATTENDANCE_EDIT');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new ApiException('Say why the attendance is changed.', 'REASON_REQUIRED', 422);
        }

        return DB::transaction(function () use ($by, $sessionId, $start, $end, $reason) {
            $s = AttendanceSession::lockForUpdate()->find($sessionId) ?? throw new ApiException('That attendance was not found.', 'NOT_FOUND', 404);
            $a = Carbon::parse($start);
            $b = $end ? Carbon::parse($end) : null;
            if ($b === null && $s->clock_out_at !== null) {
                throw new ApiException('A closed attendance needs an end time.', 'BAD_VALUE', 422);
            }
            $this->checkSpan($a, $b ?? now());
            $this->noOverlap($s->staff_id, $a, $b ?? now(), $s->id);
            foreach (['clock_in_at' => $a, 'clock_out_at' => $b] as $field => $new) {
                $old = $s->{$field};
                if (($old?->toDateTimeString()) !== ($new?->toDateTimeString())) {
                    DB::table('attendance_adjustments')->insert(['uuid' => (string) Str::uuid(), 'session_id' => $s->id, 'adjusted_by_staff_id' => $by->id, 'field' => $field, 'original_value' => $old, 'new_value' => $new, 'reason' => mb_substr($reason, 0, 255), 'created_at' => now()]);
                }
            }
            $s->forceFill(['clock_in_at' => $a, 'clock_out_at' => $b, 'note' => mb_substr($reason, 0, 255), 'accept_rule' => null, 'accepted_in_at' => null, 'accepted_out_at' => null, 'accepted_minutes' => null, 'accepted_at' => null, 'accepted_by_staff_id' => null])->save();
            AuditLogger::log('attendance_edited', null, ['attendance_session_id' => $s->id, 'reason' => $reason], null, $by->id);

            return $s;
        });
    }

    public function delete(Staff $by, int $sessionId, string $reason): void
    {
        $this->need($by, 'ATTENDANCE_EDIT');
        if (mb_strlen(trim($reason)) < 3) {
            throw new ApiException('Say why the attendance is deleted.', 'REASON_REQUIRED', 422);
        }
        DB::transaction(function () use ($by, $sessionId, $reason) {
            $s = AttendanceSession::lockForUpdate()->find($sessionId) ?? throw new ApiException('That attendance was not found.', 'NOT_FOUND', 404);
            if ($s->clock_out_at === null) {
                throw new ApiException('Close the open attendance before deleting it.', 'OPEN_ATTENDANCE', 409);
            }
            $s->forceFill(['voided_at' => now(), 'note' => mb_substr('Deleted: '.trim($reason), 0, 255)])->save();
            AuditLogger::log('attendance_deleted', null, ['attendance_session_id' => $s->id, 'staff_id' => $s->staff_id, 'reason' => $reason], null, $by->id);
        });
    }

    private function checkSpan(Carbon $a, Carbon $b): void
    {
        if ($b->lte($a)) {
            throw new ApiException('The end must be after the start.', 'BAD_VALUE', 422);
        }
        if ($b->gt(now()->addMinute())) {
            throw new ApiException('An attendance cannot end in the future.', 'BAD_VALUE', 422);
        }
        if ($a->diffInMinutes($b) > self::maxShiftMinutes()) {
            throw new ApiException('That is longer than the '.(self::maxShiftMinutes() / 60).' hours allowed for one working day.', 'OVER_MAX_HOURS', 422);
        }
    }

    private function noOverlap(int $staffId, Carbon $a, Carbon $b, ?int $ignore): void
    {
        $q = AttendanceSession::where('staff_id', $staffId)->where('clock_in_at', '<', $b)->where(fn ($w) => $w->whereNull('clock_out_at')->orWhere('clock_out_at', '>', $a));
        $ignore && $q->where('id', '!=', $ignore);
        if ($q->exists()) {
            throw new ApiException('That overlaps another attendance of the same person.', 'OVERLAP', 409);
        }
    }

    // ---------------------------------------------------------------- report and terminal switch

    /** @return array<string, mixed> */
    public function report(Staff $by, string $from, string $to, bool $unclosed = true): array
    {
        $this->need($by, 'ATTENDANCE_REPORT');
        $a = Carbon::parse($from)->startOfDay();
        $b = Carbon::parse($to)->endOfDay();
        if ($b->lt($a) || $a->diffInDays($b) > 62) {
            throw new ApiException('Choose a period of up to 62 days.', 'BAD_VALUE', 422);
        }
        $q = AttendanceSession::with('staff')->where('clock_in_at', '<=', $b)->where(fn ($w) => $w->whereNull('clock_out_at')->orWhere('clock_out_at', '>=', $a))->orderBy('clock_in_at');
        $unclosed || $q->whereNotNull('clock_out_at');
        $rows = $q->get()->map(fn ($s) => [
            'name' => $s->staff?->name, 'date' => $s->clock_in_at->toDateString(), 'in' => $s->clock_in_at->format('H:i').($s->clock_in_at->lt($a) ? '*' : ''), 'out' => $s->clock_out_at ? $s->clock_out_at->format('H:i').($s->clock_out_at->gt($b) ? '*' : '') : null,
            'worked_min' => $s->clock_in_at->diffInMinutes($s->clock_out_at ?? now()), 'credited_min' => $s->accepted_minutes, 'rule' => $s->accept_rule ? self::RULES[$s->accept_rule] : null, 'comment' => $s->note,
        ])->values();

        return ['from' => $a->toDateString(), 'to' => $b->toDateString(), 'rows' => $rows, 'total_worked_min' => (int) $rows->sum('worked_min'), 'total_credited_min' => (int) $rows->sum('credited_min')];
    }
}
