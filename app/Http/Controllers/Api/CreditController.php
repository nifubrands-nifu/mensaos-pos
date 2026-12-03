<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CreditAccount;
use App\Models\Order;
use App\Services\Orders\OrderPresenter;
use App\Services\Payments\PaymentService;
use App\Services\Payments\PaymentSummary;
use App\Services\Service\CreditService;
use App\Services\Service\DepositService;
use App\Services\Service\HouseAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Company credit accounts, and the two ways a bill can be settled without a till payment: the booking's deposit, or a company account. */
class CreditController extends Controller
{
    public function __construct(private readonly CreditService $credit, private readonly DepositService $deposits, private readonly PaymentService $payments, private readonly OrderPresenter $presenter) {}

    /** Every active company with its account (if any). */
    public function index(): JsonResponse
    {
        $accounts = CreditAccount::all()->keyBy('company_id');

        return response()->json(['ok' => true, 'methods' => DepositService::METHODS, 'companies' => Company::where('is_active', true)->orderBy('name')->get()->map(fn ($c) => [
            'company_id' => $c->id, 'name' => $c->name, 'contact' => $c->contact_name, 'phone' => $c->phone,
            'account' => isset($accounts[$c->id]) ? CreditService::present($accounts[$c->id]) : null,
        ])->values()]);
    }

    public function request(Request $request): JsonResponse
    {
        $in = $request->validate(['company_id' => ['required', 'integer', 'exists:companies,id'], 'requested_limit' => ['nullable', 'numeric', 'min:0'], 'terms_days' => ['nullable', 'integer', 'min:1', 'max:365'], 'notes' => ['nullable', 'string', 'max:300']]);
        $a = $this->credit->request($request->user(), Company::findOrFail($in['company_id']), $in['notes'] ?? null, isset($in['requested_limit']) ? (string) $in['requested_limit'] : null, $in['terms_days'] ?? null);

        return response()->json(['ok' => true, 'account' => CreditService::present($a)], 201);
    }

    public function approve(Request $request, CreditAccount $account): JsonResponse
    {
        $in = $request->validate(['credit_limit' => ['required', 'numeric', 'min:0.01'], 'terms_days' => ['nullable', 'integer', 'min:1', 'max:365'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return response()->json(['ok' => true, 'account' => CreditService::present($this->credit->approve($request->user(), $account, (string) $in['credit_limit'], $in['terms_days'] ?? null, $in['authorizer_pin'] ?? null))]);
    }

    public function suspend(Request $request, CreditAccount $account): JsonResponse
    {
        $in = $request->validate(['reason' => ['nullable', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);

        return response()->json(['ok' => true, 'account' => CreditService::present($this->credit->suspend($request->user(), $account, $in['reason'] ?? null, $in['authorizer_pin'] ?? null))]);
    }

    public function statement(CreditAccount $account): JsonResponse
    {
        return response()->json(['ok' => true] + $this->credit->statement($account));
    }

    public function receive(Request $request, CreditAccount $account): JsonResponse
    {
        $in = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'method' => ['required', 'string', 'max:20'], 'reference' => ['nullable', 'string', 'max:100'], 'note' => ['nullable', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $this->credit->receivePayment($request->user(), $account, (string) $in['amount'], $in['method'], $in['reference'] ?? null, $in['note'] ?? null, $in['authorizer_pin'] ?? null);

        return response()->json(['ok' => true] + $this->credit->statement($account->refresh()), 201);
    }

    // ------------------------------------------------------------------ settling a bill

    /** What else (besides the till methods) can settle this order: the booking's deposit and the company accounts. */
    public function options(Request $request, Order $order): JsonResponse
    {
        $this->mayView($request, $order);
        $res = \App\Models\Reservation::where('order_id', $order->id)->first();

        return response()->json(['ok' => true,
            'deposit' => ['available' => number_format($this->deposits->availableFor($order) / 100, 2, '.', ''), 'reservation_id' => $res?->id],
            'accounts' => CreditAccount::where('status', 'approved')->get()->map(fn ($a) => CreditService::present($a))->values(),
            'default_company_id' => $res?->company_id,
            'house' => \App\Models\HouseAccount::where('is_active', true)->orderBy('kind')->orderBy('name')->get()->map(fn ($a) => HouseAccountService::present($a))->values(),
            'default_house_id' => $order->waiter_id ? app(HouseAccountService::class)->staffAccountFor((int) $order->waiter_id)?->id : null,
        ]);
    }

    public function applyDeposit(Request $request, Order $order): JsonResponse
    {
        $this->mayView($request, $order);
        $r = $this->deposits->apply($order, $request->user());

        return $this->reply($request, $order, $r['payment'], ['applied' => number_format($r['applied'] / 100, 2, '.', '')]);
    }

    public function charge(Request $request, Order $order): JsonResponse
    {
        $this->mayView($request, $order);
        $in = $request->validate(['company_id' => ['required', 'integer'], 'amount' => ['nullable', 'numeric', 'min:0.01'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $account = CreditAccount::where('company_id', $in['company_id'])->first() ?? throw new ApiException('That company has no credit account.', 'CREDIT_NOT_ACTIVE', 409);
        $r = $this->credit->charge($request->user(), $order, $account, isset($in['amount']) ? (string) $in['amount'] : null, $in['authorizer_pin'] ?? null);

        return $this->reply($request, $order, $r['payment'], ['charged' => number_format($r['charged'] / 100, 2, '.', '')]);
    }

    /** @param array<string, mixed> $extra */
    private function reply(Request $request, Order $order, \App\Models\Payment $p, array $extra): JsonResponse
    {
        $order->refresh();

        return response()->json(['ok' => true, 'payment' => PaymentSummary::row($p), 'summary' => $this->payments->summary($order), 'closed' => ! $order->isLive(),
            'order' => $this->presenter->present($order, $request->user())] + $extra, 201);
    }

    private function mayView(Request $request, Order $order): void
    {
        $u = $request->user();
        if ((int) $order->waiter_id !== (int) $u->id && ! $u->hasPermission('F_AOT') && ! $u->isManager()) {
            throw new ApiException("That is another server's order.", 'FORBIDDEN', 403);
        }
    }
}
