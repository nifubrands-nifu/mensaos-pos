<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\HouseAccount;
use App\Models\Order;
use App\Models\Staff;
use App\Services\Orders\OrderPresenter;
use App\Services\Payments\PaymentService;
use App\Services\Payments\PaymentSummary;
use App\Services\Service\HouseAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** House accounts (staff to pay, complimentary, other): set-up, repayments and statements. The service checks the rights, so a PIN can confirm. */
class HouseAccountController extends Controller
{
    public function __construct(private readonly HouseAccountService $house, private readonly PaymentService $payments, private readonly OrderPresenter $presenter) {}

    public function index(): JsonResponse
    {
        return response()->json(['ok' => true, 'kinds' => HouseAccountService::KINDS, 'managed' => HouseAccountService::managedByBackOffice(),
            'accounts' => HouseAccount::orderBy('kind')->orderBy('name')->get()->map(fn ($a) => HouseAccountService::present($a))->values(),
            'staff' => Staff::orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $a = $this->house->save($request->user(), null, $this->rules($request, true), $request->input('authorizer_pin'));

        return response()->json(['ok' => true, 'account' => HouseAccountService::present($a)], 201);
    }

    public function update(Request $request, HouseAccount $account): JsonResponse
    {
        $a = $this->house->save($request->user(), $account, $this->rules($request, false), $request->input('authorizer_pin'));

        return response()->json(['ok' => true, 'account' => HouseAccountService::present($a)]);
    }

    public function staffAccounts(Request $request): JsonResponse
    {
        $n = $this->house->createForAllStaff($request->user(), $request->input('authorizer_pin'));

        return response()->json(['ok' => true, 'created' => $n], 201);
    }

    public function repay(Request $request, HouseAccount $account): JsonResponse
    {
        $in = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'method' => ['required', 'in:payroll,cash'], 'note' => ['nullable', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $this->house->repay($request->user(), $account, (string) $in['amount'], $in['method'], $in['note'] ?? null, $in['authorizer_pin'] ?? null);

        return response()->json(['ok' => true] + $this->house->statement($account->refresh()), 201);
    }

    public function statement(HouseAccount $account): JsonResponse
    {
        return response()->json(['ok' => true] + $this->house->statement($account));
    }

    /** Settle (part of) an order to a house account from the pay screen. */
    public function charge(Request $request, Order $order): JsonResponse
    {
        $u = $request->user();
        if ((int) $order->waiter_id !== (int) $u->id && ! $u->hasPermission('F_AOT') && ! $u->isManager()) {
            throw new ApiException("That is another server's order.", 'FORBIDDEN', 403);
        }
        $in = $request->validate(['account_id' => ['required', 'integer'], 'amount' => ['nullable', 'numeric', 'min:0.01'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $account = HouseAccount::find($in['account_id']) ?? throw new ApiException('That account does not exist.', 'NOT_FOUND', 404);
        $r = $this->house->charge($u, $order, $account, isset($in['amount']) ? (string) $in['amount'] : null, $in['authorizer_pin'] ?? null);
        $order->refresh();

        return response()->json(['ok' => true, 'payment' => PaymentSummary::row($r['payment']), 'summary' => $this->payments->summary($order), 'closed' => ! $order->isLive(),
            'order' => $this->presenter->present($order, $u), 'charged' => number_format($r['charged'] / 100, 2, '.', '')], 201);
    }

    /** @return array<string, mixed> */
    private function rules(Request $request, bool $creating): array
    {
        return $request->validate([
            'kind' => [$creating ? 'required' : 'nullable', 'in:staff,complimentary,other'], 'name' => ['nullable', 'string', 'max:100'], 'staff_id' => ['nullable', 'integer'],
            'debt_limit' => ['nullable', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:300'], 'is_active' => ['nullable', 'boolean'],
        ]);
    }
}
