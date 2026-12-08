<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\Till\TillService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The cash register: my shift, cash in and out, no-sale, closing and handing over. */
class TillController extends Controller
{
    public function __construct(private readonly TillService $till) {}

    public function show(Request $request): JsonResponse
    {
        $shift = $this->till->current($request->user()->id);

        $venue = $shift ?? \App\Models\TillShift::where('status', 'open')->orderByDesc('id')->first();

        return response()->json(['ok' => true, 'banner' => $venue ? ['opened_by' => \App\Models\Staff::find($venue->opened_by_id ?: $venue->cashier_id)?->name, 'cashier' => \App\Models\Staff::find($venue->cashier_staff_id)?->name] : null, 'shift' => $shift ? $this->till->summary($shift, ! $request->user()->isManager()) : null, 'carried' => $this->till->carriedOrders($request->user()), 'cashiers' => $this->cashiers($request), 'currency_symbol' => (string) config('pos.currency_symbol', ''), 'movement_types' => \App\Services\Sync\SyncConfig::movementTypes()]);
    }

    public function open(Request $request): JsonResponse
    {
        $in = $request->validate(['opening_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'comment' => ['nullable', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return response()->json(['ok' => true, 'shift' => $this->blind($request, $this->till->open($request->user(), isset($in['opening_amount']) ? (string) $in['opening_amount'] : null, $in['comment'] ?? null, $in['authorizer_pin'] ?? null))], 201);
    }

    /** The open orders that would stop this shift closing, with the server responsible for each. */
    public function closeCheck(Request $request): JsonResponse
    {
        $shift = $this->till->current($request->user()->id);

        return response()->json(['ok' => true, 'shift' => $shift ? $this->till->summary($shift, ! $request->user()->isManager()) : null, 'pending' => $shift ? $this->till->pendingOrders($request->user(), $shift) : []]);
    }

    public function resolveOrders(Request $request): JsonResponse
    {
        $in = $request->validate(['orders' => ['required', 'array', 'min:1', 'max:200'], 'orders.*.order_id' => ['required', 'integer'], 'orders.*.action' => ['required', 'in:carry,staff'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $results = $this->till->resolveOrders($request->user(), $in['orders'], $in['authorizer_pin'] ?? null);
        $shift = $this->till->current($request->user()->id);

        return response()->json(['ok' => true, 'results' => $results, 'pending' => $shift ? $this->till->pendingOrders($request->user(), $shift) : []]);
    }

    public function movement(Request $request, string $type): JsonResponse
    {
        $in = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:10000000'], 'reason' => ['nullable', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12'], 'movement_type' => ['nullable', 'string', 'max:40'], 'reference' => ['nullable', 'string', 'max:100']]);

        return response()->json(['ok' => true, 'shift' => $this->blind($request, $this->till->movement($request->user(), $type, isset($in['amount']) ? (string) $in['amount'] : null, $in['reason'] ?? null, $in['authorizer_pin'] ?? null, $in['movement_type'] ?? null, $in['reference'] ?? null))]);
    }

    public function close(Request $request): JsonResponse
    {
        $in = $request->validate(['counted_cash' => ['required', 'numeric', 'min:0'], 'note' => ['nullable', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        $r = $this->till->close($request->user(), (string) $in['counted_cash'], $in['note'] ?? null, $in['authorizer_pin'] ?? null);

        return response()->json(['ok' => true, 'shift' => $r['recount'] ? ['id' => $r['id'] ?? null, 'status' => $r['status'] ?? 'open'] : $r, 'recount' => $r['recount'], 'attempts_left' => $r['attempts_left'], 'message' => $r['message']]);
    }

    public function handover(Request $request): JsonResponse
    {
        $in = $request->validate(['to_staff_id' => ['required', 'integer'], 'counted_cash' => ['required', 'numeric', 'min:0'], 'note' => ['nullable', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        $r = $this->till->handover($request->user(), (int) $in['to_staff_id'], (string) $in['counted_cash'], $in['note'] ?? null, $in['authorizer_pin'] ?? null);

        return response()->json(['ok' => true, 'shift' => $r['recount'] ? ['id' => $r['id'] ?? null, 'status' => $r['status'] ?? 'open'] : $r, 'recount' => $r['recount'], 'attempts_left' => $r['attempts_left'], 'message' => $r['message']]);
    }

    /** A cashier is never shown what the drawer should hold while the shift is open: they count it blind when closing. Managers see it. */
    private function blind(Request $request, array $shift): array
    {
        if ($shift['status'] === 'open' && ! $request->user()->isManager()) {
            $shift['expected_cash'] = null;
        }

        return $shift;
    }

    /** @return list<array{id: int, name: string}> clocked-in colleagues who could take the till */
    private function cashiers(Request $request): array
    {
        $att = app(AttendanceService::class);

        return Staff::where('id', '!=', $request->user()->id)->orderBy('name')->get(['id', 'name'])
            ->filter(fn ($s) => $att->hasActiveSession($s->id))->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()->all();
    }
}
