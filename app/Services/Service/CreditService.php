<?php

namespace App\Services\Service;

use App\Exceptions\ApiException;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\CreditAccount;
use App\Models\CreditEntry;
use App\Models\Order;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Orders\Authorization;
use App\Services\Orders\TotalsService;
use App\Services\Payments\LedgerPayments;
use App\Services\Payments\PaymentService;
use App\Services\Till\TillService;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * Company credit accounts. Anyone who manages bookings may ASK for an account for a company; it stays "pending" and
 * unusable until someone with CREDIT_APPROVE (or their PIN) approves it and sets a limit. Charging a bill to it needs
 * CREDIT_CHARGE (or a PIN), and going over the limit needs CREDIT_APPROVE. The ledger (credit_entries) is the truth:
 * balance owed = charges - payments received.
 */
class CreditService
{
    public function __construct(private readonly Authorization $auth, private readonly TillService $till, private readonly LedgerPayments $ledger, private readonly PaymentService $payments) {}

    public static function balanceCents(int $accountId): int
    {
        $rows = CreditEntry::where('account_id', $accountId)->get(['type', 'amount']);

        return (int) round(($rows->where('type', 'charge')->sum('amount') - $rows->where('type', 'payment')->sum('amount')) * 100);
    }

    /** @return array<string, mixed> */
    public static function present(CreditAccount $a): array
    {
        $bal = self::balanceCents($a->id);
        $limit = TotalsService::cents($a->credit_limit);

        return [
            'id' => $a->id, 'company_id' => $a->company_id, 'company' => $a->company?->name ?? Company::find($a->company_id)?->name, 'status' => $a->status,
            'credit_limit' => TotalsService::fmt($limit), 'terms_days' => (int) $a->terms_days, 'notes' => $a->notes,
            'balance' => TotalsService::fmt($bal), 'available' => TotalsService::fmt(max(0, $limit - $bal)),
            'approved_at' => $a->approved_at?->toIso8601String(),
        ];
    }

    public function request(Staff $staff, Company $company, ?string $notes, ?string $limit, ?int $terms): CreditAccount
    {
        if (CreditAccount::where('company_id', $company->id)->exists()) {
            throw new ApiException('This company already has a credit account request or account.', 'CREDIT_EXISTS', 409);
        }
        $a = CreditAccount::create(['company_id' => $company->id, 'status' => 'pending', 'credit_limit' => TotalsService::cents($limit ?? '0') / 100,
            'terms_days' => max(1, min(365, (int) ($terms ?: 30))), 'notes' => $notes ? mb_substr(trim($notes), 0, 300) : null, 'requested_by_staff_id' => $staff->id]);
        AuditLogger::log(AuditEvents::CREDIT_REQUESTED, null, ['company' => $company->name, 'requested_limit' => TotalsService::fmt(TotalsService::cents($limit ?? '0'))], null, $staff->id,
            ['entity_type' => 'credit_account', 'entity_id' => $a->id]);

        return $a;
    }

    public function approve(Staff $staff, CreditAccount $a, string $limit, ?int $terms, ?string $pin): CreditAccount
    {
        $by = $this->auth->require($staff, ['CREDIT_APPROVE'], $pin, 'approve a credit account');
        $cents = TotalsService::cents($limit);
        if ($cents <= 0) {
            throw new ApiException('Set a credit limit above zero.', 'BAD_VALUE', 422);
        }
        $a->update(['status' => 'approved', 'credit_limit' => $cents / 100, 'terms_days' => $terms ? max(1, min(365, $terms)) : $a->terms_days,
            'approved_by_staff_id' => ($by ?? $staff)->id, 'approved_at' => now()]);
        AuditLogger::log(AuditEvents::CREDIT_APPROVED, null, ['company_id' => $a->company_id, 'limit' => TotalsService::fmt($cents), 'terms_days' => (int) $a->terms_days], $by?->id, $staff->id,
            ['entity_type' => 'credit_account', 'entity_id' => $a->id]);

        return $a->refresh();
    }

    public function suspend(Staff $staff, CreditAccount $a, ?string $reason, ?string $pin): CreditAccount
    {
        $by = $this->auth->require($staff, ['CREDIT_APPROVE'], $pin, 'suspend a credit account');
        $a->update(['status' => 'suspended']);
        AuditLogger::log(AuditEvents::CREDIT_SUSPENDED, null, ['company_id' => $a->company_id, 'reason' => $reason], $by?->id, $staff->id, ['entity_type' => 'credit_account', 'entity_id' => $a->id]);

        return $a->refresh();
    }

    /**
     * Settles the order's balance (or $amount of it) to the company's account.
     *
     * @return array{payment: \App\Models\Payment, charged: int, closed: bool}
     */
    public function charge(Staff $staff, Order $order, CreditAccount $a, ?string $amount, ?string $pin): array
    {
        $by = $this->auth->require($staff, ['CREDIT_CHARGE'], $pin, 'put a bill on a company account');
        $closed = false;
        $out = DB::transaction(function () use ($staff, $order, $a, $amount, $pin, $by, &$closed) {
            $acct = CreditAccount::lockForUpdate()->findOrFail($a->id);
            if ($acct->status !== 'approved') {
                throw new ApiException($acct->status === 'pending' ? 'This account has not been approved yet.' : 'This account is suspended.', 'CREDIT_NOT_ACTIVE', 409);
            }
            $o = Order::lockForUpdate()->findOrFail($order->id);
            $balance = $this->ledger->payable($o, $staff);
            $cents = ($amount === null || $amount === '') ? $balance : TotalsService::cents($amount);
            if ($cents <= 0 || $cents > $balance) {
                throw new ApiException('Choose an amount between 0.01 and the balance of '.TotalsService::fmt($balance).'.', 'BAD_VALUE', 422);
            }
            $limit = TotalsService::cents($acct->credit_limit);
            $owed = self::balanceCents($acct->id);
            $overBy = null;
            if ($owed + $cents > $limit) {
                $overBy = $this->auth->require($staff, ['CREDIT_APPROVE'], $pin, 'go over a credit limit');   // null when the actor holds it; the audit entry records the overrun
            }
            $name = Company::find($acct->company_id)?->name ?? 'company';
            $p = $this->ledger->record($o, $staff, 'credit-account', 'credit', 'On account: '.$name, $cents, ['credit_account_id' => $acct->id, 'company_id' => $acct->company_id]);
            CreditEntry::create(['account_id' => $acct->id, 'type' => 'charge', 'amount' => $cents / 100, 'order_id' => $o->id, 'payment_id' => $p->id, 'note' => 'Order #'.$o->id,
                'staff_id' => $staff->id, 'authorized_by_id' => ($overBy ?? $by)?->id]);
            AuditLogger::log(AuditEvents::CREDIT_CHARGED, $o->id, ['company' => $name, 'amount' => TotalsService::fmt($cents), 'balance_after' => TotalsService::fmt($owed + $cents), 'over_limit' => $owed + $cents > $limit],
                ($overBy ?? $by)?->id, $staff->id, ['entity_type' => 'credit_account', 'entity_id' => $acct->id]);
            $closed = $this->payments->settle($o->refresh(), $staff);

            return ['payment' => $p, 'charged' => $cents];
        });

        return $out + ['closed' => $closed];
    }

    /** The company pays (part of) what it owes. Cash goes into the till; other methods need their reference. */
    public function receivePayment(Staff $staff, CreditAccount $a, string $amount, string $method, ?string $reference, ?string $note, ?string $pin): CreditEntry
    {
        $by = $this->auth->require($staff, ['CREDIT_CHARGE'], $pin, 'receive a payment on a company account');
        if (! isset(DepositService::METHODS[$method])) {
            throw new ApiException('Choose how it was paid.', 'BAD_VALUE', 422);
        }
        $cents = TotalsService::cents($amount);
        if ($cents <= 0) {
            throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
        }
        $reference = trim((string) $reference);
        if ($method !== 'cash' && mb_strlen($reference) < 3) {
            throw new ApiException('Enter the payment reference.', 'REFERENCE_REQUIRED', 422);
        }

        return DB::transaction(function () use ($staff, $a, $cents, $method, $reference, $note, $by) {
            $acct = CreditAccount::lockForUpdate()->findOrFail($a->id);
            $owed = self::balanceCents($acct->id);
            if ($cents > $owed) {
                throw new ApiException('The account only owes '.TotalsService::fmt($owed).'.', 'AMOUNT_EXCEEDS_BALANCE', 422);
            }
            $shift = $this->till->ensure($staff->id);
            $name = Company::find($acct->company_id)?->name ?? 'company';
            if ($method === 'cash') {
                CashMovement::create(['shift_id' => $shift->id, 'type' => 'deposit', 'amount' => $cents / 100, 'reason' => mb_substr('Account payment: '.$name, 0, 250), 'staff_id' => $staff->id]);
            }
            $e = CreditEntry::create(['account_id' => $acct->id, 'type' => 'payment', 'amount' => $cents / 100, 'method' => $method, 'reference' => $reference ?: null,
                'note' => $note ? mb_substr(trim($note), 0, 250) : null, 'shift_id' => $shift->id, 'staff_id' => $staff->id, 'authorized_by_id' => $by?->id]);
            AuditLogger::log(AuditEvents::CREDIT_PAYMENT, null, ['company' => $name, 'amount' => TotalsService::fmt($cents), 'method' => $method, 'balance_after' => TotalsService::fmt($owed - $cents)],
                $by?->id, $staff->id, ['entity_type' => 'credit_account', 'entity_id' => $acct->id]);

            return $e;
        });
    }

    /** @return array<string, mixed> */
    public function statement(CreditAccount $a): array
    {
        $run = 0;
        $rows = CreditEntry::where('account_id', $a->id)->orderBy('id')->get()->map(function ($e) use (&$run) {
            $c = (int) round($e->amount * 100) * ($e->type === 'charge' ? 1 : -1);
            $run += $c;

            return ['id' => $e->id, 'type' => $e->type, 'amount' => number_format((float) $e->amount, 2, '.', ''), 'order_id' => $e->order_id, 'method' => $e->method,
                'reference' => $e->reference, 'note' => $e->note, 'at' => $e->created_at?->toIso8601String(), 'balance' => TotalsService::fmt($run)];
        })->reverse()->values()->all();

        return ['account' => self::present($a), 'entries' => $rows];
    }
}
