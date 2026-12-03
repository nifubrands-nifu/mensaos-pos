<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\Kitchen\KitchenService;
use App\Services\PinIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The kitchen and dispatch screens without a sign-in. Anyone can watch the board; every change carries the person's own code
 * (their PIN), which says who staged the order. Kitchen stages need KITCHEN_COOK; serving and dispatch steps need KITCHEN_DISPATCH
 * or KITCHEN_COOK (chefs have dispatch rights automatically).
 */
class StationController extends Controller
{
    public function __construct(private readonly KitchenService $kitchen, private readonly PinIdentifier $pins, private readonly AttendanceService $attendance) {}

    private function open(): void
    {
        if (! config('pos.kitchen.open_station', true)) {
            throw new ApiException('The open kitchen screen is switched off. Sign in to use it.', 'STATION_CLOSED', 403);
        }
    }

    public function board(Request $request): JsonResponse
    {
        $this->open();

        return response()->json(['ok' => true] + $this->kitchen->board(KitchenService::placeFilter($request->query('place'))));
    }

    /** The order status board: what a waiting guest may see. Order numbers, a first name and the step; never items, tables or staff. */
    public function status(): JsonResponse
    {
        $this->open();
        $this->kitchen->autoServe();

        return response()->json(['ok' => true, 'server_time' => now()->toIso8601String()] + app(\App\Services\Kitchen\DelcoSteps::class)->board());
    }

    public function recipe(Request $request, int $item): JsonResponse
    {
        $this->open();

        return response()->json(['ok' => true, 'recipe' => $this->kitchen->recipe($item, max(0.001, (float) $request->query('qty', 1)))]);
    }

    /** Who is at the screen: the code must belong to an active, clocked-in person who may do this kind of step. */
    private function who(Request $request, string $kind): Staff
    {
        $this->open();
        $key = 'station-fail:'.$request->ip();
        if ((int) Cache::get($key, 0) >= (int) config('pos.login_max_attempts', 5)) {
            throw new ApiException('Too many wrong codes. Wait a minute and try again.', 'LOCKED', 429);
        }
        $code = trim((string) $request->input('code', ''));
        $staff = $code === '' ? null : $this->pins->identify($code);
        if (! $staff) {
            Cache::put($key, (int) Cache::get($key, 0) + 1, (int) config('pos.login_lockout_seconds', 60));
            throw new ApiException($code === '' ? 'Enter your code.' : 'That code is not right.', 'CODE_INVALID', 401);
        }
        Cache::forget($key);
        if (! $this->attendance->activeSession($staff->id)) {
            throw new ApiException('Clock in first, then use the kitchen screen.', 'ATTENDANCE_REQUIRED', 403);
        }
        $ok = $staff->hasPermission('KITCHEN_COOK') || ($kind === 'dispatch' && $staff->hasPermission('KITCHEN_DISPATCH'));
        if (! $ok) {
            throw new ApiException($kind === 'dispatch' ? 'You do not have dispatch rights.' : 'Only a chef can stage orders in the kitchen.', 'NOT_ALLOWED', 403);
        }

        return $staff;
    }

    /** Runs the matching kitchen action as the person who entered the code. */
    public function act(Request $request, string $kind, string $method, ...$args): JsonResponse
    {
        $staff = $this->who($request, $kind);
        $request->setUserResolver(fn () => $staff);
        if ($method === 'step') {
            $args[0] = \App\Models\Order::findOrFail($args[0]);
        }
        $r = app(KitchenController::class)->{$method}($request, ...$args);
        $data = $r->getData(true);
        $data['by'] = $staff->name;

        return response()->json($data, $r->getStatusCode());
    }
}
