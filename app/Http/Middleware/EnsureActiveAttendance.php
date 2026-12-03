<?php

namespace App\Http\Middleware;

use App\Models\AttendanceSession;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second half of the attendance gate (AUTHENTICATED + CLOCKED_IN = POS ELIGIBLE).
 * Sign-in checks attendance once; this checks it on every protected request, so
 * a clock-out, or a hand-edited browser, can never keep a POS session alive.
 */
class EnsureActiveAttendance
{
    public function handle(Request $request, Closure $next): Response
    {
        $staff = $request->user();
        if ($request->attributes->has('token_attendance_session_id')) {
            return $this->handleToken($request, $next);
        }
        if ($staff?->attendance_exempt) {
            return $next($request);                       // the default Admin is not an employee on the clock
        }
        $sessionId = $request->session()->get('attendance_session_id');
        $attendance = $sessionId ? AttendanceSession::find($sessionId) : null;

        if (! $attendance || (int) $attendance->staff_id !== (int) $staff->id || ! $attendance->isActive()) {
            AuditLogger::log(AuditEvents::POS_SESSION_ENDED, null, [
                'reason' => 'attendance_ended', 'attendance_session_id' => $sessionId,
            ], null, $staff->id);

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'ok' => false,
                'code' => 'ATTENDANCE_REQUIRED',
                'error' => 'Please clock in first.',
            ], 401);
        }

        return $next($request);
    }

    /** API v1: the token carries its attendance session; clocking out kills the token. No cookie session exists here. */
    private function handleToken(Request $request, Closure $next): Response
    {
        $staff = $request->user();
        $sessionId = (int) $request->attributes->get('token_attendance_session_id');
        $attendance = AttendanceSession::find($sessionId);
        if (! $attendance || (int) $attendance->staff_id !== (int) $staff->id || ! $attendance->isActive()) {
            $row = $request->attributes->get('staff_token');
            $row && \App\Services\Auth\StaffTokens::revoke($row->id);
            AuditLogger::log(AuditEvents::POS_SESSION_ENDED, null, ['reason' => 'attendance_ended', 'attendance_session_id' => $sessionId, 'via' => 'api_v1'], null, $staff->id);

            return response()->json(['ok' => false, 'code' => 'ATTENDANCE_REQUIRED', 'error' => 'Please clock in first.'], 401);
        }

        return $next($request);
    }
}
