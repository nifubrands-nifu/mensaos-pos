<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEvent;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use App\Services\PinIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Endpoints for attendance only (not menu). Identification is by PIN
 * because the page lives on a shared device where nobody is signed in to the POS.
 */
class AttendanceController extends Controller
{
    public function __construct(
        private readonly PinIdentifier $pins,
        private readonly AttendanceService $attendance,
        private readonly \App\Services\Attendance\Breaks $breaks,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $staff = $this->identify($request);
        if ($staff instanceof JsonResponse) {
            return $staff;
        }

        return response()->json(['ok' => true] + $this->snapshot($staff));
    }

    public function clockIn(Request $request): JsonResponse
    {
        $staff = $this->identify($request);
        if ($staff instanceof JsonResponse) {
            return $staff;
        }

        $outcome = $this->attendance->record($staff->id, AttendanceEvent::CLOCK_IN, 'PIN');
        $already = $outcome['result'] === AttendanceService::ALREADY_CLOCKED_IN;

        return response()->json([
            'ok' => true,
            'already' => $already,
            'message' => $already
                ? 'You are already clocked in.'
                : "Clocked in. Welcome, {$staff->name}.",
        ] + $this->snapshot($staff));
    }

    public function clockOut(Request $request): JsonResponse
    {
        $staff = $this->identify($request);
        if ($staff instanceof JsonResponse) {
            return $staff;
        }

        if (! $this->attendance->hasActiveSession($staff->id)) {
            return response()->json([
                'ok' => false, 'code' => 'NOT_CLOCKED_IN', 'error' => 'You are not clocked in.',
            ] + $this->snapshot($staff), 409);
        }

        // Store policy for clocking out while orders are still open:
        // allow, warn (needs confirm=true) or block.
        $open = $this->attendance->openOrdersCount($staff->id);
        $policy = config('pos.attendance.open_orders_on_clock_out');
        if ($open > 0 && $policy === 'block') {
            return response()->json([
                'ok' => false, 'code' => 'OPEN_ORDERS',
                'error' => "You still have {$open} open ".($open === 1 ? 'order' : 'orders').'. Close or transfer them before clocking out.',
            ] + $this->snapshot($staff), 409);
        }
        if ($open > 0 && $policy === 'warn' && ! $request->boolean('confirm')) {
            return response()->json([
                'ok' => false, 'code' => 'OPEN_ORDERS_CONFIRM',
                'error' => "You still have {$open} open ".($open === 1 ? 'order' : 'orders').'. Clock out anyway?',
            ] + $this->snapshot($staff), 409);
        }

        $this->attendance->record($staff->id, AttendanceEvent::CLOCK_OUT, 'PIN', null, ['open_orders' => $open]);

        return response()->json([
            'ok' => true,
            'message' => "Clocked out. Goodbye, {$staff->name}.",
        ] + $this->snapshot($staff));
    }

    /** Who is here: names and times only, no PIN needed, so the screen can show it between uses. */
    public function board(): JsonResponse
    {
        return response()->json(['ok' => true, 'here' => $this->breaks->board()]);
    }

    public function breakStart(Request $request): JsonResponse
    {
        $staff = $this->identify($request);
        if ($staff instanceof JsonResponse) {
            return $staff;
        }
        $b = $this->breaks->start($staff->id, (string) $request->input('kind', 'meal'));

        return response()->json(['ok' => true, 'message' => $staff->name.', enjoy your '.strtolower(\App\Services\Attendance\Breaks::KINDS[$b->kind]).'.'] + $this->snapshot($staff));
    }

    public function breakEnd(Request $request): JsonResponse
    {
        $staff = $this->identify($request);
        if ($staff instanceof JsonResponse) {
            return $staff;
        }
        $this->breaks->end($staff->id);

        return response()->json(['ok' => true, 'message' => 'Welcome back, '.$staff->name.'.'] + $this->snapshot($staff));
    }

    public function week(Request $request): JsonResponse
    {
        $staff = $this->identify($request);
        if ($staff instanceof JsonResponse) {
            return $staff;
        }

        return response()->json(['ok' => true, 'week' => $this->breaks->week($staff->id)] + $this->snapshot($staff));
    }

    /** @return Staff|JsonResponse the identified employee, or the error response to return */
    private function identify(Request $request): Staff|JsonResponse
    {
        $key = 'attendance-pin:'.$request->ip();
        $max = config('pos.login_max_attempts');

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return response()->json([
                'ok' => false,
                'error' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).'s.',
            ], 429);
        }

        $staff = $this->pins->identify(trim((string) $request->input('pin', '')));
        if (! $staff) {
            RateLimiter::hit($key, config('pos.login_lockout_seconds'));
            AuditLogger::log(AuditEvents::ATTENDANCE_PIN_REJECTED, null, ['ip' => $request->ip()]);

            return response()->json(['ok' => false, 'error' => 'Incorrect PIN.'], 401);
        }

        RateLimiter::clear($key);

        return $staff;
    }

    /** @return array<string, mixed> */
    private function snapshot(Staff $staff): array
    {
        $session = $this->attendance->activeSession($staff->id);

        return [
            'staff' => ['id' => $staff->id, 'name' => $staff->name],
            'status' => $session ? 'clocked_in' : 'clocked_out',
            'since' => $session?->clock_in_at->toIso8601String(),
            'open_orders' => $this->attendance->openOrdersCount($staff->id),
            'can_manage' => $staff->hasPermission('ATTENDANCE_VIEW'),
            'on_break' => ($b = $this->breaks->open($staff->id)) ? ['kind' => $b->kind, 'since' => \Illuminate\Support\Carbon::parse($b->started_at)->toIso8601String()] : null,
            // Clock events are saved on this POS first and reach the Back Office when it is reachable; this says how many are still waiting.
            'pending_sync' => (int) \Illuminate\Support\Facades\DB::table('sync_outbox')->whereNull('sent_at')->where('type', 'like', 'attendance.%')->count(),
        ];
    }
}
