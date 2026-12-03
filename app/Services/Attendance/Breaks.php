<?php

namespace App\Services\Attendance;

use App\Exceptions\ApiException;
use App\Models\AttendanceSession;
use App\Models\Staff;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Breaks, the who-is-here board and the personal week for the clock-in station. Clock in/out itself stays in AttendanceService. */
class Breaks
{
    public const KINDS = ['meal' => 'Meal break', 'rest' => 'Rest break'];

    public function __construct(private readonly AttendanceService $attendance) {}

    public function open(int $staffId): ?object
    {
        return DB::table('attendance_breaks')->where('staff_id', $staffId)->whereNull('ended_at')->first();
    }

    public function start(int $staffId, string $kind): object
    {
        $session = $this->attendance->activeSession($staffId) ?? throw new ApiException('Clock in first, then start a break.', 'NOT_CLOCKED_IN', 409);
        if ($this->open($staffId)) {
            throw new ApiException('You are already on a break.', 'ALREADY_ON_BREAK', 409);
        }
        $kind = isset(self::KINDS[$kind]) ? $kind : 'meal';
        $id = DB::table('attendance_breaks')->insertGetId(['uuid' => (string) Str::uuid(), 'session_id' => $session->id, 'staff_id' => $staffId, 'kind' => $kind, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('attendance_breaks')->find($id);
    }

    public function end(int $staffId): object
    {
        $b = $this->open($staffId) ?? throw new ApiException('You are not on a break.', 'NOT_ON_BREAK', 409);
        DB::table('attendance_breaks')->where('id', $b->id)->update(['ended_at' => now(), 'updated_at' => now()]);

        return DB::table('attendance_breaks')->find($b->id);
    }

    /** Closing a session ends any break still running, so paid time is never inflated. */
    public function endAllFor(int $staffId): void
    {
        DB::table('attendance_breaks')->where('staff_id', $staffId)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<array<string, mixed>> everyone clocked in now, and whether they are on a break */
    public function board(): array
    {
        $rows = AttendanceSession::whereNull('clock_out_at')->orderBy('clock_in_at')->get();
        $names = Staff::whereIn('id', $rows->pluck('staff_id'))->pluck('name', 'id');
        $breaks = DB::table('attendance_breaks')->whereNull('ended_at')->get()->keyBy('staff_id');

        return $rows->map(fn ($s) => ['name' => $names[$s->staff_id] ?? '—', 'since' => $s->clock_in_at->toIso8601String(), 'on_break' => isset($breaks[$s->staff_id]), 'break_kind' => $breaks[$s->staff_id]->kind ?? null])->all();
    }

    /** @return array{days: list<array<string, mixed>>, total_min: int, break_min: int} the last seven days of the person's sessions, net of breaks */
    public function week(int $staffId): array
    {
        $from = now()->subDays(6)->startOfDay();
        $sessions = AttendanceSession::where('staff_id', $staffId)->where('clock_in_at', '>=', $from)->orderBy('clock_in_at')->get();
        $brk = DB::table('attendance_breaks')->where('staff_id', $staffId)->where('started_at', '>=', $from)->get()->groupBy('session_id');
        $days = [];
        $total = $bt = 0;
        foreach ($sessions as $s) {
            $end = $s->clock_out_at ?? now();
            $bm = 0;
            foreach ($brk[$s->id] ?? [] as $b) {
                $bm += (int) Carbon::parse($b->started_at)->diffInMinutes($b->ended_at ? Carbon::parse($b->ended_at) : now());
            }
            $gross = max(0, (int) $s->clock_in_at->diffInMinutes($end));
            $net = max(0, $gross - $bm);
            $days[] = ['date' => $s->clock_in_at->toDateString(), 'in' => $s->clock_in_at->format('H:i'), 'out' => $s->clock_out_at?->format('H:i'), 'break_min' => $bm, 'net_min' => $net, 'open' => $s->clock_out_at === null];
            $total += $net;
            $bt += $bm;
        }

        return ['days' => $days, 'total_min' => $total, 'break_min' => $bt];
    }
}
