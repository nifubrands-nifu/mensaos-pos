<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\DeletionReason;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Services\Orders\GuestBillService;
use App\Services\Orders\ItemSplitter;
use App\Services\Orders\OrderMover;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use App\Services\Orders\TransferService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Guests, splitting, dividing, guest bills, transfers and merges (Phase 6). */
class OrderWorkflowController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly OrderPresenter $presenter,
        private readonly TransferService $transfers,
        private readonly GuestBillService $bills,
        private readonly ItemSplitter $splitter,
        private readonly OrderMover $mover,
    ) {}

    private function respond(Request $request, Order $order, Closure $change, bool $requireEditable = true, array $extra = []): JsonResponse
    {
        $revision = (int) $request->input('revision');
        $updated = $this->orders->mutate($order->id, $revision, $request->user(), $change, $requireEditable);

        return response()->json(['ok' => true, 'order' => $this->presenter->present($updated, $request->user())]
            + ($this->orders->notices ? ['notices' => $this->orders->notices] : []) + $extra);
    }

    private function rev(Request $r): array
    {
        return $r->validate(['revision' => ['required', 'integer', 'min:1'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
    }

    /** Deletion reasons the cashier may choose from (configured in the back office). */
    public function reasons(): JsonResponse
    {
        return response()->json(['ok' => true, 'reasons' => DeletionReason::where('is_active', true)->orderBy('position')->get()->map(fn ($r) => [
            'code' => $r->code, 'name' => $r->name, 'requires_comment' => $r->requires_comment, 'writes_off_stock' => $r->writes_off_stock,
            'allow' => array_keys(array_filter(['house' => $r->allow_house, 'waiter' => $r->allow_waiter, 'employee' => $r->allow_employee])),
        ])->values()]);
    }

    public function targets(Request $request, Order $order): JsonResponse
    {
        return response()->json(['ok' => true] + $this->transfers->targets($order, $request->user()));
    }

    // ------------------------------------------------------------------ guests

    public function guestCount(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'count' => ['required', 'integer', 'min:1', 'max:50'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return $this->respond($request, $order, function (Order $o) use ($request, $in) {
            $o->isLive() || throw new ApiException('This order is no longer open.', 'ORDER_NOT_EDITABLE', 409);
            $this->orders->setGuestCount($o, $request->user(), (int) $in['count'], $in['authorizer_pin'] ?? null);
        }, requireEditable: false);
    }

    public function deleteGuest(Request $request, Order $order, int $guest): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'mode' => ['required', 'in:delete,transfer'],
            'reason' => ['nullable', 'string', 'max:255'], 'reason_code' => ['nullable', 'string', 'max:40'], 'comment' => ['nullable', 'string', 'max:255'],
            'write_off' => ['nullable', 'array'], 'authorizer_pin' => ['nullable', 'string', 'max:12'],
        ]);

        return $this->respond($request, $order, fn (Order $o) => $this->orders->deleteGuest($o, $request->user(), $guest, $in['mode'], $in['reason'] ?? null, $in));
    }

    // ------------------------------------------------------------------ splitting and dividing

    public function split(Request $request, Order $order, int $line): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'mode' => ['required', 'in:guests,parts,unequal'],
            'guests' => ['nullable', 'array', 'max:50'], 'guests.*' => ['integer'], 'divisor' => ['nullable', 'integer'], 'first_part' => ['nullable', 'numeric'],
        ]);
        $result = null;
        $r = $this->respond($request, $order, function (Order $o) use ($line, $in, &$result) {
            $l = OrderItem::where('order_id', $o->id)->where('is_modifier', false)->find($line) ?? throw new ApiException('That item is not on this order.', 'NOT_FOUND', 404);
            $result = $this->splitter->split($o, $l, $in['mode'], $in);
        });

        return $r->setData($r->getData(true) + ['split' => $result]);
    }

    /**
     * Divides an order among guests. moves: [{line_id, qty}] moves a counted amount; each + line_ids moves the
     * same number of portions from every selected line, capped at the smallest portion count among them.
     */
    public function divide(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'to_guest' => ['required', 'integer', 'min:1'],
            'moves' => ['nullable', 'array', 'max:60'], 'moves.*.line_id' => ['required_with:moves', 'integer'], 'moves.*.qty' => ['nullable', 'numeric'],
            'each' => ['nullable', 'numeric', 'min:0.001'], 'line_ids' => ['nullable', 'array', 'max:60'], 'line_ids.*' => ['integer'],
        ]);
        $info = ['moved' => []];
        $r = $this->respond($request, $order, function (Order $o) use ($in, &$info) {
            $to = (int) $in['to_guest'];
            $this->mover->assertGuest($o, $to);
            $moves = [];
            if (isset($in['each'])) {
                $lines = $this->mover->heads($o, $in['line_ids'] ?? []);
                $cap = (float) $lines->min('qty');
                $each = min((float) $in['each'], $cap);
                $info += ['requested' => (float) $in['each'], 'moved_each' => $each, 'cap' => $cap, 'capped' => $each < (float) $in['each']];
                foreach ($lines as $l) {
                    $moves[] = [$l, $each];
                }
            } else {
                foreach ($in['moves'] ?? [] as $m) {
                    $l = OrderItem::where('order_id', $o->id)->where('is_modifier', false)->find($m['line_id']) ?? throw new ApiException('That item is not on this order.', 'NOT_FOUND', 404);
                    $moves[] = [$l, isset($m['qty']) ? (float) $m['qty'] : (float) $l->qty];
                }
            }
            if (! $moves) {
                throw new ApiException('Select what to move.', 'BAD_REQUEST', 422);
            }
            foreach ($moves as [$l, $q]) {
                if ((int) $l->guest_number === $to) {
                    continue;
                }
                $moved = $this->mover->portionToGuest($o, $l, $q, $to);
                $info['moved'][] = ['id' => $moved->id, 'qty' => (float) $moved->qty];
            }
            if ($w = $this->mover->fixedDiscountWarning($o)) {
                $this->orders->notices[] = $w;
            }
        });

        return $r->setData($r->getData(true) + ['divide' => $info]);
    }

    // ------------------------------------------------------------------ guest bills

    public function guestBill(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'guests' => ['nullable', 'array', 'max:50'], 'guests.*' => ['integer'], 'isolate' => ['nullable', 'boolean'],
        ]);
        $result = null;
        $r = $this->respond($request, $order, function (Order $o) use ($request, $in, &$result) {
            $result = $this->bills->print($o, $request->user(), $in['guests'] ?? null, (bool) ($in['isolate'] ?? false), $this->orders);
        }, requireEditable: false);

        $extra = ['bill' => ['id' => $result['bill']->id, 'guests' => $result['bill']->guest_numbers, 'total' => $result['bill']->total, 'order_id' => $result['order']->id],
            'print_job' => ['id' => $result['print_job']->id, 'status' => $result['print_job']->status]];
        // The isolated order is the one to check out; the screen should open it.
        if ($result['order']->id !== $order->id) {
            $extra['order_id'] = $result['order']->id;
        }

        return $r->setData($r->getData(true) + $extra);
    }

    /** Splits the whole bill evenly between N guests and prints a bill for each. */
    public function splitBill(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'parts' => ['required', 'integer', 'min:2', 'max:20'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $bills = [];
        $r = $this->respond($request, $order, function (Order $o) use ($request, $in, &$bills) {
            $bills = $this->bills->splitEvenly($o, $request->user(), (int) $in['parts'], $in['authorizer_pin'] ?? null, $this->orders);
        }, requireEditable: false);

        return $r->setData($r->getData(true) + ['bills' => array_map(fn ($b) => ['id' => $b->id, 'guests' => $b->guest_numbers, 'total' => $b->total], $bills)]);
    }

    public function voidGuestBill(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:255'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return $this->respond($request, $order, fn (Order $o) => $this->bills->void($o, $request->user(), $in['reason'], $in['authorizer_pin'] ?? null), requireEditable: false);
    }

    // ------------------------------------------------------------------ transfers and merges

    public function transferWaiter(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'waiter_id' => ['required', 'integer'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return $this->respond($request, $order, fn (Order $o) => $this->transfers->waiter($o, $request->user(), (int) $in['waiter_id'], $in['authorizer_pin'] ?? null));
    }

    public function transferTable(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'table_id' => ['required', 'integer'], 'waiter_id' => ['nullable', 'integer'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return $this->respond($request, $order, fn (Order $o) => $this->transfers->table($o, $request->user(), (int) $in['table_id'], $in['authorizer_pin'] ?? null, isset($in['waiter_id']) ? (int) $in['waiter_id'] : null));
    }

    public function setTables(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'table_ids' => ['required', 'array', 'min:1', 'max:30'], 'table_ids.*' => ['integer'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return $this->respond($request, $order, fn (Order $o) => $this->transfers->setTables($o, $request->user(), $in['table_ids'], $in['authorizer_pin'] ?? null));
    }

    public function convert(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'to' => ['required', 'in:table,tab'], 'table_id' => ['nullable', 'integer'], 'tab_name' => ['nullable', 'string', 'max:80'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return $this->respond($request, $order, fn (Order $o) => $this->transfers->convert($o, $request->user(), $in['to'], $in['table_id'] ?? null, $in['tab_name'] ?? null, $in['authorizer_pin'] ?? null));
    }

    /** Selected items (or whole guests) to a new order, or into an existing one. */
    public function transferItems(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'line_ids' => ['nullable', 'array', 'max:100'], 'line_ids.*' => ['integer'],
            'guests' => ['nullable', 'array', 'max:50'], 'guests.*' => ['integer'], 'to_waiter_id' => ['nullable', 'integer'],
            'to_table_id' => ['nullable', 'integer'], 'to_order_id' => ['nullable', 'integer'], 'authorizer_pin' => ['nullable', 'string', 'max:12'],
        ]);
        $target = null;
        $r = $this->respond($request, $order, function (Order $o) use ($request, $in, &$target) {
            $pin = $in['authorizer_pin'] ?? null;
            $target = ! empty($in['to_order_id'])
                ? $this->transfers->itemsToOrder($o, $request->user(), $in['line_ids'] ?? [], $in['guests'] ?? [], (int) $in['to_order_id'], $pin)
                : $this->transfers->itemsToNewOrder($o, $request->user(), $in['line_ids'] ?? [], $in['guests'] ?? [], $in['to_waiter_id'] ?? null, $in['to_table_id'] ?? null, $pin);
        });

        return $r->setData($r->getData(true) + ['target_order_id' => $target->id]);
    }

    public function merge(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'dest_order_id' => ['nullable', 'integer'], 'dest_table_id' => ['nullable', 'integer'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        if (empty($in['dest_order_id']) && empty($in['dest_table_id'])) {
            throw new ApiException('Choose the table or order to combine with.', 'BAD_REQUEST', 422);
        }
        $dest = null;
        $r = $this->respond($request, $order, function (Order $o) use ($request, $in, &$dest) {
            $dest = $this->transfers->merge($o, $request->user(), $in['dest_order_id'] ?? null, $in['dest_table_id'] ?? null, $in['authorizer_pin'] ?? null);
        }, requireEditable: true);

        return $r->setData($r->getData(true) + ['target_order_id' => $dest->id]);
    }
}
