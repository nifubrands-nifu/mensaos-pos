<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\LanGuard;
use App\Services\Attendance\AttendanceService;
use App\Services\Auth\StaffTokens;
use App\Services\AuditLogger;
use App\Services\PinIdentifier;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** API v1 sign-in for the phone apps: a PIN becomes a bearer token that lives as long as the person is clocked in. */
class TokenController extends Controller
{
    public function __construct(private readonly PinIdentifier $pins, private readonly AttendanceService $attendance) {}

    public function login(Request $request): JsonResponse
    {
        $in = $request->validate(['pin' => ['required', 'string', 'max:20'], 'device_name' => ['nullable', 'string', 'max:60']]);
        $pin = trim($in['pin']);
        $ip = LanGuard::clientIp($request);
        // Lockout per device address: N wrong PINs, then a pause (the till's session lockout cannot work without a session).
        $key = 'v1-login-fail:'.$ip;
        $max = (int) config('pos.login_max_attempts', 5);
        if ((int) Cache::get($key, 0) >= $max) {
            return response()->json(['ok' => false, 'error' => 'Too many attempts. Wait a minute and try again.', 'code' => 'LOCKED'], 429);
        }
        $staff = ctype_digit($pin) ? $this->pins->identify($pin) : null;
        if (! $staff) {
            Cache::put($key, (int) Cache::get($key, 0) + 1, now()->addSeconds((int) config('pos.login_lockout_seconds', 60)));

            return response()->json(['ok' => false, 'error' => 'Incorrect PIN.'], 401);
        }
        $att = $this->attendance->activeSession($staff->id);
        if (! $att) {
            AuditLogger::log(AuditEvents::POS_ACCESS_DENIED, null, ['reason' => 'ATTENDANCE_REQUIRED', 'via' => 'api_v1'], null, $staff->id);

            return response()->json(['ok' => false, 'code' => 'ATTENDANCE_REQUIRED', 'error' => 'Please clock in first.'], 403);
        }
        Cache::forget($key);
        $t = StaffTokens::issue($staff, $att->id, $in['device_name'] ?? null, $ip);
        AuditLogger::log(AuditEvents::POS_SESSION_STARTED, null, ['attendance_session_id' => $att->id, 'via' => 'api_v1', 'device' => $in['device_name'] ?? null], null, $staff->id);
        $staff->forceFill(['last_login_at' => now()])->save();

        return response()->json(['ok' => true] + $t + ['staff' => ['id' => $staff->id, 'name' => $staff->name, 'role' => $staff->role], 'permissions' => $staff->permissionCodes(), 'views' => $staff->allowedViews()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $row = $request->attributes->get('staff_token');
        $row && StaffTokens::revoke($row->id);
        $row && AuditLogger::log(AuditEvents::POS_SESSION_ENDED, null, ['reason' => 'logout', 'via' => 'api_v1'], null, $row->staff_id);

        return response()->json(['ok' => true]);
    }
}
