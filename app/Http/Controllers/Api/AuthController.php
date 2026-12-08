<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use App\Services\PinIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function __construct(
        private readonly PinIdentifier $pins,
        private readonly AttendanceService $attendance,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $pin = trim((string) $request->input('pin', ''));

        if ($pin === '' || ! ctype_digit($pin)) {
            return response()->json(['ok' => false, 'error' => 'Enter a valid PIN.'], 400);
        }

        // Simple per-session lockout: N failed attempts -> M second cooldown.
        // Fine for a single-terminal POS; a shared deployment should key this
        // by IP + terminal id instead of session alone.
        $session = $request->session();
        $lockedUntil = (int) $session->get('login_locked_until', 0);
        if ($lockedUntil > time()) {
            return response()->json([
                'ok' => false,
                'error' => 'Too many attempts. Try again in '.($lockedUntil - time()).'s.',
            ], 429);
        }

        $matched = $this->pins->identify($pin);

        if (! $matched) {
            $attempts = (int) $session->get('login_attempts', 0) + 1;
            $session->put('login_attempts', $attempts);
            if ($attempts >= config('pos.login_max_attempts')) {
                $session->put('login_locked_until', time() + config('pos.login_lockout_seconds'));
                $session->put('login_attempts', 0);
            }

            return response()->json(['ok' => false, 'error' => 'Incorrect PIN.'], 401);
        }

        // Attendance gate: a valid PIN proves identity, not that the employee is
        // clocked in. No active attendance session means no POS session.
        $attendanceSession = $this->attendance->activeSession($matched->id);
        // "Clock in and sign in": the person pressed that button on the sign-in screen after being told they are not clocked in.
        // It is the same clock-in as the attendance page (same service, same event, same sync to the Back Office).
        if (! $attendanceSession && ! $matched->attendance_exempt && $request->boolean('clock_in')) {
            $attendanceSession = $this->attendance->record($matched->id, \App\Models\AttendanceEvent::CLOCK_IN, 'PIN', null, ['via' => 'sign_in'])['session'];
        }
        if (! $attendanceSession && ! $matched->attendance_exempt) {      // the Admin is exempt, as with the password sign-in it replaces
            AuditLogger::log(AuditEvents::POS_ACCESS_DENIED, null, ['reason' => 'ATTENDANCE_REQUIRED'], null, $matched->id);

            return response()->json([
                'ok' => false,
                'code' => 'ATTENDANCE_REQUIRED',
                'error' => 'Please clock in first.',
            ], 403);
        }

        Auth::login($matched);
        $request->session()->regenerate(); // prevent session fixation on a shared terminal
        $session->forget(['login_attempts', 'login_locked_until']);
        $attendanceSession && $session->put('attendance_session_id', $attendanceSession->id);

        AuditLogger::log(AuditEvents::POS_SESSION_STARTED, null, ['attendance_session_id' => $attendanceSession?->id]);

        $matched->forceFill(['last_login_at' => now()])->save();

        return response()->json(['ok' => true, 'staff' => self::staffPayload($matched)]);
    }

    /** Username and password sign-in (the default Admin and Back Office users flagged for it). Same lockout as the PIN pad. */
    public function loginPassword(Request $request): JsonResponse
    {
        $in = $request->validate(['username' => ['required', 'string', 'max:60'], 'password' => ['required', 'string', 'max:200']]);
        // Once the till is set up everybody signs in by PIN, except the System Admin (made in the Back Office and synced here), who signs in with the Back Office username and password.
        if (\App\Services\Hub\Install::status()['configured'] && mb_strtolower($in['username']) !== mb_strtolower(\App\Services\Auth\DefaultAdmin::USERNAME)) {
            return response()->json(['ok' => false, 'code' => 'PIN_ONLY', 'error' => 'Sign in with your PIN.'], 403);
        }
        $session = $request->session();
        if ((int) $session->get('login_locked_until', 0) > time()) {
            return response()->json(['ok' => false, 'error' => 'Too many attempts. Try again in '.((int) $session->get('login_locked_until') - time()).'s.'], 429);
        }
        $staff = Staff::where('username', $in['username'])->where('is_active', true)->first();
        if (! $staff || ! $staff->password_hash || ! \Illuminate\Support\Facades\Hash::check($in['password'], $staff->password_hash)) {
            $n = (int) $session->get('login_attempts', 0) + 1;
            $session->put('login_attempts', $n);
            if ($n >= config('pos.login_max_attempts')) {
                $session->put('login_locked_until', time() + config('pos.login_lockout_seconds'));
                $session->put('login_attempts', 0);
            }

            return response()->json(['ok' => false, 'error' => 'Wrong username or password.'], 401);
        }
        $attendanceSession = $this->attendance->activeSession($staff->id);
        if (! $attendanceSession && ! $staff->attendance_exempt) {
            AuditLogger::log(AuditEvents::POS_ACCESS_DENIED, null, ['reason' => 'ATTENDANCE_REQUIRED'], null, $staff->id);

            return response()->json(['ok' => false, 'code' => 'ATTENDANCE_REQUIRED', 'error' => 'Please clock in first.'], 403);
        }
        Auth::login($staff);
        $request->session()->regenerate();
        $session->forget(['login_attempts', 'login_locked_until']);
        $attendanceSession && $session->put('attendance_session_id', $attendanceSession->id);
        AuditLogger::log(AuditEvents::POS_SESSION_STARTED, null, ['attendance_session_id' => $attendanceSession?->id, 'via' => 'password']);
        $staff->forceFill(['last_login_at' => now()])->save();

        return response()->json(['ok' => true, 'staff' => self::staffPayload($staff)]);
    }

    public function logout(Request $request): JsonResponse
    {
        if (Auth::check()) {
            AuditLogger::log(AuditEvents::POS_SESSION_ENDED, null, [
                'reason' => 'logout', 'attendance_session_id' => $request->session()->get('attendance_session_id'),
            ]);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        $attendance = $this->attendance->activeSession($request->user()->id);

        return response()->json([
            'ok' => true,
            'staff' => self::staffPayload($request->user()),
            'attendance' => ['clocked_in_at' => $attendance?->clock_in_at->toIso8601String()],
        ]);
    }

    /** Role -> allowed Orders-section views for the signed-in staff member. */
    public function permissions(Request $request): JsonResponse
    {
        $staff = $request->user();

        return response()->json([
            'ok' => true,
            'role' => $staff->role,
            'views' => $staff->allowedViews(),
            'permissions' => $staff->permissionCodes(),
        ]);
    }

    private static function staffPayload(Staff $staff): array
    {
        return ['id' => $staff->id, 'name' => $staff->name, 'role' => $staff->role, 'home' => $staff->homeHref()];
    }
}
