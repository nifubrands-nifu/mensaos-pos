<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\Attendance\AttendanceControl;
use App\Services\PinIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** The manager side of the attendance station. Identified by PIN on every call (like the clock itself); the right is checked per action. */
class AttendanceControlController extends Controller
{
    public function __construct(private readonly AttendanceControl $control, private readonly PinIdentifier $pins) {}

    private function who(Request $request): Staff
    {
        $key = 'attendance-control:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, (int) config('pos.login_max_attempts'))) {
            throw new ApiException('Too many attempts. Try again in '.RateLimiter::availableIn($key).'s.', 'THROTTLED', 429);
        }
        $s = $this->pins->identify(trim((string) $request->input('pin', '')));
        if (! $s) {
            RateLimiter::hit($key, (int) config('pos.login_lockout_seconds'));
            throw new ApiException('Incorrect PIN.', 'AUTH_INVALID', 401);
        }
        RateLimiter::clear($key);

        return $s;
    }

    public function day(Request $request): JsonResponse
    {
        $r = $this->control->day($this->who($request), (string) $request->input('date', now()->toDateString()), ['attendance' => $request->input('attendance', 'all'), 'position' => $request->input('position'), 'everyone' => $request->boolean('everyone')]);

        return response()->json(['ok' => true] + $r);
    }

    public function accept(Request $request): JsonResponse
    {
        $s = $this->control->accept($this->who($request), (int) $request->input('session_id'), (string) $request->input('rule'));

        return response()->json(['ok' => true, 'minutes' => $s->accepted_minutes]);
    }

    public function force(Request $request): JsonResponse
    {
        $s = $this->control->forceClose($this->who($request), (int) $request->input('staff_id'), $request->input('approver_pin'));

        return response()->json(['ok' => true, 'session_id' => $s->id]);
    }

    public function add(Request $request): JsonResponse
    {
        $in = $request->validate(['staff_id' => ['required', 'integer'], 'start' => ['required', 'date'], 'end' => ['required', 'date'], 'comment' => ['nullable', 'string', 'max:255']]);
        $s = $this->control->add($this->who($request), (int) $in['staff_id'], $in['start'], $in['end'], $in['comment'] ?? null, $request->input('approver_pin'));

        return response()->json(['ok' => true, 'session_id' => $s->id], 201);
    }

    public function edit(Request $request): JsonResponse
    {
        $in = $request->validate(['session_id' => ['required', 'integer'], 'start' => ['required', 'date'], 'end' => ['nullable', 'date'], 'reason' => ['required', 'string', 'max:255']]);
        $s = $this->control->edit($this->who($request), (int) $in['session_id'], $in['start'], $in['end'] ?? null, $in['reason']);

        return response()->json(['ok' => true, 'session_id' => $s->id]);
    }

    public function delete(Request $request): JsonResponse
    {
        $this->control->delete($this->who($request), (int) $request->input('session_id'), (string) $request->input('reason'));

        return response()->json(['ok' => true]);
    }

    public function report(Request $request): JsonResponse
    {
        $r = $this->control->report($this->who($request), (string) $request->input('from', now()->toDateString()), (string) $request->input('to', now()->toDateString()), $request->boolean('unclosed', true));

        return response()->json(['ok' => true] + $r);
    }
}
