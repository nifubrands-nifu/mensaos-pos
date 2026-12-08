<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use App\Services\Orders\TotalsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly OrderPresenter $presenter,
        private readonly TotalsService $totals,
    ) {}

    /** Opens a real order for a free table (tapping an available table on the Floor Plan). */
    public function open(Request $request): JsonResponse
    {
        $tableId = (int) $request->input('table_id', 0);
        if ($tableId <= 0) {
            return response()->json(['ok' => false, 'error' => 'A valid table_id is required.', 'code' => 'BAD_REQUEST'], 400);
        }

        $more = array_values(array_filter(array_map('intval', (array) $request->input('table_ids', [])), fn ($t) => $t > 0 && $t !== $tableId));
        \App\Services\Service\TableAssignments::assertMay($request->user(), array_merge([$tableId], $more));
        $order = $this->orders->openTable($request->user(), $tableId, max(1, (int) $request->input('guest_count', 1)), $more);

        return response()->json(['ok' => true, 'order_id' => $order->id, 'revision' => $order->revision]);
    }

    /** Quick Receipt: a sale with no table and no guest count. Capability-gated (ORDER_QUICK). */
    public function quick(Request $request): JsonResponse
    {
        $order = $this->orders->openNamed($request->user(), 'quick_service', null, null, 1);

        return response()->json(['ok' => true, 'order_id' => $order->id, 'revision' => $order->revision]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        return response()->json(['ok' => true, 'order' => $this->presenter->present($order, $request->user())]);
    }

    /** Server-computed totals: the browser's numbers are only previews of these. */
    public function totals(Order $order): JsonResponse
    {
        $order->load('items');

        return response()->json(['ok' => true, 'revision' => $order->revision] + ['totals' => collect($this->totals->forOrder($order))->except(['lines', 'row_amounts'])->all()]);
    }

    public function addItem(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'item_id' => ['required', 'integer'],
            'qty' => ['nullable', 'numeric'],
            'guest' => ['nullable', 'integer', 'min:1'],
            'size_id' => ['nullable', 'integer'],
            'modifier_option_ids' => ['nullable', 'array', 'max:30'],
            'modifier_option_ids.*' => ['integer'],
            'client_key' => ['nullable', 'string', 'max:64'],
            ...self::entryRules(),
        ]);
        $in['client_key'] ??= $request->header('Idempotency-Key');

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->addItem($o, $request->user(), $in));
    }

    /** Validation shared by add and update for the Phase 5 fields. */
    private static function entryRules(): array
    {
        return [
            'modifiers' => ['sometimes', 'array', 'max:40'],
            'modifiers.*.option_id' => ['required', 'integer'],
            'modifiers.*.qty' => ['nullable', 'integer', 'min:0', 'max:20'],
            'modifiers.*.half' => ['nullable', 'integer', 'min:0', 'max:2'],
            'course_no' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:50'],
            'split_item_id' => ['sometimes', 'nullable', 'integer'],
            'weight' => ['sometimes', 'array'],
            'weight.gross_kg' => ['required_with:weight', 'numeric'],
            'weight.source' => ['nullable', 'string', 'max:10'],
            'weight.scale_status' => ['nullable', 'string', 'max:20'],
            'weight.containers' => ['nullable', 'array', 'max:10'],
            'weight.containers.*.ingredient' => ['required'],
            'weight.containers.*.count' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }

    /** Post-cook weight correction on an already-sent weighed item. */
    public function adjustWeight(Request $request, Order $order, int $line): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'net_kg' => ['required', 'numeric'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $raw = $request->all();

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->adjustWeight($o, $request->user(), $line, (float) $in['net_kg'], $in['reason'], $raw));
    }

    public function mixLink(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'line_ids' => ['required', 'array', 'min:2', 'max:4'], 'line_ids.*' => ['integer']]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->linkMix($o, $in['line_ids']));
    }

    public function mixRatios(Request $request, Order $order, int $group): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'ratios' => ['required', 'array', 'min:2', 'max:4']]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->setMixRatios($o, $group, $in['ratios']));
    }

    public function mixUnlink(Request $request, Order $order, int $group): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->unlinkMix($o, $group));
    }

    public function fireNextCourse(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'guest' => ['nullable', 'integer', 'min:1', 'max:99']]);
        $job = null;
        $response = $this->respond($request, $order, $in['revision'], function (Order $o) use ($request, $in, &$job) {
            $job = $this->orders->fireNextCourse($o->load(['table:id,label', 'waiter:id,name']), $request->user(), isset($in['guest']) ? (int) $in['guest'] : null);
        });

        return $response->setData($response->getData(true) + ['print_job' => ['id' => $job->id, 'status' => $job->status]]);
    }

    public function fireCourse(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'course_no' => ['required', 'integer', 'min:1', 'max:20'], 'guest' => ['nullable', 'integer', 'min:1', 'max:99']]);
        $job = null;
        $response = $this->respond($request, $order, $in['revision'], function (Order $o) use ($request, $in, &$job) {
            $job = $this->orders->fireCourse($o, $request->user(), (int) $in['course_no'], isset($in['guest']) ? (int) $in['guest'] : null);
        });

        return $response->setData($response->getData(true) + ['print_job' => ['id' => $job->id, 'status' => $job->status]]);
    }

    public function comment(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'text' => ['required', 'string', 'min:1', 'max:120'],
            'guest' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['nullable', 'integer'],
        ]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->addComment($o, $request->user(), $in['text'], $in['guest'] ?? null, $in['item_id'] ?? null));
    }

    public function updateItem(Request $request, Order $order, int $line): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'qty' => ['sometimes', 'numeric'],
            'guest' => ['sometimes', 'integer', 'min:1'],
            'modifier_option_ids' => ['sometimes', 'array', 'max:30'],
            'modifier_option_ids.*' => ['integer'],
            'item_id' => ['sometimes', 'integer'],
            'size_id' => ['sometimes', 'nullable', 'integer'],
            'reset' => ['sometimes', 'boolean'],
            ...self::entryRules(),
        ]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->updateItem($o, $request->user(), $line, $in));
    }

    public function deleteItem(Request $request, Order $order, int $line): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
            'reason_code' => ['nullable', 'string', 'max:40'],
            'comment' => ['nullable', 'string', 'max:255'],
            'write_off' => ['nullable', 'array'],
            'write_off.type' => ['nullable', 'in:house,waiter,employee'],
            'write_off.staff_id' => ['nullable', 'integer'],
            'authorizer_pin' => ['nullable', 'string', 'max:12'],
        ]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->deleteItem($o, $request->user(), $line, $in['reason'] ?? null, $in));
    }

    public function addGuest(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->addGuest($o));
    }

    public function fire(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        if ($order->order_type === 'quick_service') {
            throw new \App\Exceptions\ApiException('Quick service orders are paid first and go to the kitchen as soon as they are paid.', 'PAY_FIRST', 409);
        }
        $job = null;
        $response = $this->respond($request, $order, $in['revision'], function (Order $o) use ($request, &$job) {
            $job = $this->orders->fire($o->load(['table:id,label', 'waiter:id,name']), $request->user());
        });

        return $response->setData($response->getData(true) + ['print_job' => ['id' => $job->id, 'status' => $job->status]]);
    }

    public function priority(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'top_priority' => ['required', 'boolean']]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->setPriority($o, (bool) $in['top_priority']));
    }

    public function adjustments(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'discount_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'surcharge_pct' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->setAdjustments($o, (float) $in['discount_pct'], (float) $in['surcharge_pct'], $request->user()));
    }

    public function hold(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->hold($o));
    }

    public function resume(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->respond($request, $order, $in['revision'], fn (Order $o) => $this->orders->resume($o), requireEditable: false);
    }

    /** Voids a whole order: ORDER_VOID (or a PIN from someone holding it) and a reason. */
    /** Delete a closed order (refund everything, mark it voided) or return it (the same, then a new order opens with the items). */
    public function closedRemoval(Request $request, Order $order, \App\Services\Orders\ClosedOrderService $svc, string $mode): JsonResponse
    {
        $in = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:80'], 'comment' => ['required', 'string', 'min:3', 'max:200'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        if ($mode === 'return') {
            $new = $svc->return($order, $request->user(), $in['reason'], $in['comment'], $in['authorizer_pin'] ?? null);

            return response()->json(['ok' => true, 'order_id' => $new->id, 'order_type' => $new->order_type]);
        }
        $svc->delete($order, $request->user(), $in['reason'], $in['comment'], $in['authorizer_pin'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function void(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:255'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $this->orders->mutate($order->id, (int) $in['revision'], $request->user(),
            fn (Order $o) => $this->orders->voidOrder($o, $request->user(), $in['reason'], $in['authorizer_pin'] ?? null),
            requireEditable: false);

        return response()->json(['ok' => true]);
    }

    /** Closes an order. With items it needs ORDER_CLOSE_UNPAID and a reason until payments exist (Phase 8). */
    public function close(Request $request): JsonResponse
    {
        $orderId = (int) $request->input('order_id', 0);
        if ($orderId <= 0) {
            return response()->json(['ok' => false, 'error' => 'A valid order_id is required.', 'code' => 'BAD_REQUEST'], 400);
        }

        $order = Order::find($orderId);
        if (! $order) {
            return response()->json(['ok' => false, 'error' => 'Order not found.', 'code' => 'NOT_FOUND'], 404);
        }
        if (! $order->isLive()) {
            return response()->json(['ok' => false, 'error' => 'Order is already closed.', 'code' => 'ORDER_NOT_EDITABLE'], 409);
        }

        $reason = $request->filled('reason') ? (string) $request->input('reason') : null;
        $revision = $request->filled('revision') ? (int) $request->input('revision') : null;

        $this->orders->mutate($orderId, $revision, $request->user(),
            fn (Order $o) => $this->orders->close($o, $request->user(), $reason, $this->totals),
            requireEditable: false);

        return response()->json(['ok' => true]);
    }

    private function respond(Request $request, Order $order, int $revision, \Closure $change, bool $requireEditable = true): JsonResponse
    {
        $updated = $this->orders->mutate($order->id, $revision, $request->user(), $change, $requireEditable);

        return response()->json(['ok' => true, 'order' => $this->presenter->present($updated, $request->user())]
            + ($this->orders->notices ? ['notices' => $this->orders->notices] : []));
    }
}
