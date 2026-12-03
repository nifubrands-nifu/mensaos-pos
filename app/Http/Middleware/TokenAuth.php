<?php

namespace App\Http\Middleware;

use App\Models\Staff;
use App\Services\Auth\StaffTokens;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** API v1: the caller is the staff member the bearer token belongs to. No cookie session is involved. */
class TokenAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer === '') {
            return $next($request);                       // public routes (login) and the 401 from `auth` for the rest
        }
        $row = StaffTokens::find($bearer);
        $staff = $row ? Staff::where('is_active', true)->find($row->staff_id) : null;
        if (! $row || ! $staff) {
            return response()->json(['ok' => false, 'error' => 'Please sign in again.', 'code' => 'TOKEN_INVALID'], 401);
        }
        StaffTokens::touch($row, LanGuard::clientIp($request));
        Auth::setUser($staff);
        $request->attributes->set('staff_token', $row);
        $request->attributes->set('token_attendance_session_id', (int) $row->attendance_session_id);

        return $next($request);
    }
}
