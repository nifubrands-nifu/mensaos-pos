<?php

namespace App\Services\Service;

use App\Exceptions\ApiException;
use App\Models\CashMovement;
use App\Models\HouseAccount;
use App\Models\HouseAccountEntry;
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
 * House accounts: places a bill can be settled to without taking money.
 *   staff          an employee's account. "Staff to pay": the bill becomes the employee's debt, repaid later (usually from wages)
 *   complimentary  a bill given away; it only accumulates as "given", nobody repays it
 *   other          anything else the venue wants to track (management, representation, wastage...)
 * The accounts are set up by someone with HOUSE_ACCOUNT_MANAGE (Back Office will host that page); charging needs
 * HOUSE_ACCOUNT_CHARGE or a PIN. Balance = charges - repayments. A charge is an ordinary succeeded payment on the
 * order (method "house"), so the order closes and totals, receipts and audit work as for any payment.
 */
class HouseAccountService
{
    public const KINDS = ['staff' => 'Staff to pay', 'complimentary' => 'Complimentary', 'other' => 'Other'];

    /** Made by the POS itself: where a till's surplus is held until someone works out whose it is. Not offered when setting up accounts. */
    public const SURPLUS_KIND = 'surplus';
    public const SURPLUS_NAME = 'Money to be accounted for';

    public function __construct(private readonly Authorization $auth, private readonly TillService $till, private readonly LedgerPayments $ledger, private readonly PaymentService $payments) {}

    public static function balanceCents(int $accountId): int
    {
        $rows = HouseAccountEntry::where('account_id', $accountId)->get(['type', 'amount']);

        return (int) round(($rows->where('type', 'charge')->sum('amount') - $rows->where('type', 'repayment')->sum('amount')) * 100);
    }

    /** @return array<string, mixed> */
    public static function present(HouseAccount $a): array
    {
        $rows = HouseAccountEntry::where('account_id', $a->id)->get(['type', 'amount']);
        $charged = (int) round($rows->where('type', 'charge')->sum('amount') * 100);
        $repaid = (int) round($rows->where('type', 'repayment')->sum('amount') * 100);

        return [
            'id' => $a->id, 'kind' => $a->kind, 'kind_label' => self::KINDS[$a->kind] ?? ($a->kind === self::SURPLUS_KIND ? 'Surplus' : $a->kind), 'name' => $a->name, 'staff_id' => $a->staff_id,
            'staff' => $a->staff_id ? Staff::find($a->staff_id)?->name : null, 'notes' => $a->notes, 'is_active' => (bool) $a->is_active, 'external' => (bool) $a->external_code,
            'debt_limit' => $a->debt_limit !== null ? TotalsService::fmt(TotalsService::cents($a->debt_limit)) : null,
            'charged' => TotalsService::fmt($charged), 'repaid' => TotalsService::fmt($repaid), 'balance' => TotalsService::fmt($charged - $repaid),
        ];
    }

    /** The one account that holds till surpluses. Made the first time it is needed. */
    public function surplusAccount(): HouseAccount
    {
        return HouseAccount::firstOrCreate(['kind' => self::SURPLUS_KIND, 'name' => self::SURPLUS_NAME], ['is_active' => true, 'notes' => 'Cash found over when a till was closed, held until it is accounted for.']);
    }

    /** The staff account a shortage is charged to: the cashier's own, made (or switched back on) when it is missing. */
    private function accountForShortage(\App\Models\Staff $cashier): HouseAccount
    {
        $a = HouseAccount::where('kind', 'staff')->where('staff_id', $cashier->id)->first();
        if (! $a) {
            return HouseAccount::create(['kind' => 'staff', 'name' => $cashier->name, 'staff_id' => $cashier->id, 'is_active' => true]);
        }
        if (! $a->is_active) {
            $a->update(['is_active' => true]);
        }

        return $a;
    }

    /** A shortage when a till closes becomes the cashier's debt at once, with no limit check: it is not a bill, it is money that is missing. */
    public function chargeShortage(\App\Models\TillShift $shift, int $cents): HouseAccountEntry
    {
        $cashier = Staff::findOrFail($shift->cashier_id);
        $a = $this->accountForShortage($cashier);
        $e = HouseAccountEntry::create(['account_id' => $a->id, 'type' => 'charge', 'amount' => $cents / 100, 'note' => 'Till shortage, shift #'.$shift->id, 'shift_id' => $shift->id, 'staff_id' => $cashier->id]);
        AuditLogger::log(AuditEvents::TILL_SHORTAGE, null, ['shift_id' => $shift->id, 'account' => $a->name, 'amount' => TotalsService::fmt($cents), 'balance_after' => TotalsService::fmt(self::balanceCents($a->id))],
            null, $cashier->id, ['entity_type' => 'house_account', 'entity_id' => $a->id]);

        return $e;
    }

    /** A surplus when a till closes is held in "Money to be accounted for". */
    public function holdSurplus(\App\Models\TillShift $shift, int $cents): HouseAccountEntry
    {
        $a = $this->surplusAccount();
        $e = HouseAccountEntry::create(['account_id' => $a->id, 'type' => 'charge', 'amount' => $cents / 100, 'note' => 'Till surplus, shift #'.$shift->id, 'shift_id' => $shift->id, 'staff_id' => $shift->cashier_id]);
        AuditLogger::log(AuditEvents::TILL_SURPLUS, null, ['shift_id' => $shift->id, 'amount' => TotalsService::fmt($cents), 'balance_after' => TotalsService::fmt(self::balanceCents($a->id))],
            null, $shift->cashier_id, ['entity_type' => 'house_account', 'entity_id' => $a->id]);

        return $e;
    }

    /**
     * The Back Office decided a cash shortage is not the cashier's to pay (written off, or put on someone else). The shortage charge is cleared once with a
     * repayment entry marked "writeoff"; the decision's id in the note makes a repeat do nothing.
     */
    public function applyBackOfficeWriteOff(int $decisionId, int $posShiftId, int $cents): bool
    {
        $shift = \App\Models\TillShift::find($posShiftId);
        $charge = $shift?->variance_entry_id ? HouseAccountEntry::find($shift->variance_entry_id) : null;
        $note = 'Cleared by Back Office decision #'.$decisionId;
        if (! $shift || ! $charge || $charge->type !== 'charge' || HouseAccountEntry::where('account_id', $charge->account_id)->where('note', $note)->exists()) {
            return false;
        }
        $amount = min($cents, (int) round($charge->amount * 100));
        if ($amount <= 0) {
            return false;
        }
        HouseAccountEntry::create(['account_id' => $charge->account_id, 'type' => 'repayment', 'amount' => $amount / 100, 'method' => 'writeoff', 'note' => $note, 'shift_id' => $shift->id, 'staff_id' => $charge->staff_id]);
        AuditLogger::log(AuditEvents::TILL_SHORTAGE, null, ['shift_id' => $shift->id, 'cleared' => TotalsService::fmt($amount), 'by' => 'Back Office decision #'.$decisionId], null, $charge->staff_id, ['entity_type' => 'house_account', 'entity_id' => $charge->account_id]);

        return true;
    }

    /**
     * The Back Office undid a write-off the till had already applied: the shortage goes back on the cashier's account, once (the reinstatement's id is in the
     * note). If the till never applied the write-off there is nothing to put back.
     */
    public function applyBackOfficeReinstatement(int $id, int $writeoffId, int $posShiftId, int $cents): bool
    {
        $shift = \App\Models\TillShift::find($posShiftId);
        $charge = $shift?->variance_entry_id ? HouseAccountEntry::find($shift->variance_entry_id) : null;
        if (! $shift || ! $charge) {
            return false;
        }
        $cleared = 'Cleared by Back Office decision #'.$writeoffId;
        $note = 'Back Office undid decision #'.$writeoffId.' (reinstatement #'.$id.')';
        $q = HouseAccountEntry::where('account_id', $charge->account_id);
        if (! (clone $q)->where('note', $cleared)->exists() || (clone $q)->where('note', $note)->exists() || $cents <= 0) {
            return false;
        }
        HouseAccountEntry::create(['account_id' => $charge->account_id, 'type' => 'charge', 'amount' => $cents / 100, 'note' => $note, 'shift_id' => $shift->id, 'staff_id' => $charge->staff_id]);
        AuditLogger::log(AuditEvents::TILL_SHORTAGE, null, ['shift_id' => $shift->id, 'reinstated' => TotalsService::fmt($cents), 'by' => $note], null, $charge->staff_id, ['entity_type' => 'house_account', 'entity_id' => $charge->account_id]);

        return true;
    }

    public function staffAccountFor(int $staffId): ?HouseAccount
    {
        return HouseAccount::where('kind', 'staff')->where('staff_id', $staffId)->where('is_active', true)->first();
    }

    // ------------------------------------------------------------------ setting up (Back Office)

    /** Once the POS is connected to a Back Office, accounts are set up there; the POS only charges and repays. */
    public static function managedByBackOffice(): bool
    {
        return \App\Services\Sync\SyncConfig::package() !== null;
    }

    private function assertSetUpHere(?HouseAccount $a): void
    {
        if (self::managedByBackOffice() && (! $a || $a->external_code)) {
            throw new ApiException('House accounts are set up in the Back Office. Ask a manager to change them there.', 'MANAGED_IN_BACK_OFFICE', 409);
        }
    }

    /** @param array<string, mixed> $in kind, name?, staff_id?, debt_limit?, notes?, is_active? */
    public function save(Staff $by, ?HouseAccount $a, array $in, ?string $pin): HouseAccount
    {
        $this->assertSetUpHere($a);
        $auth = $this->auth->require($by, ['HOUSE_ACCOUNT_MANAGE'], $pin, 'set up house accounts');
        $kind = $a ? $a->kind : (string) ($in['kind'] ?? '');
        if (! isset(self::KINDS[$kind])) {
            throw new ApiException('Choose the kind of account.', 'BAD_VALUE', 422);
        }
        $staffId = null;
        $name = trim((string) ($in['name'] ?? ($a?->name ?? '')));
        if ($kind === 'staff') {
            $staffId = $a ? $a->staff_id : (int) ($in['staff_id'] ?? 0);
            $emp = Staff::find($staffId) ?? throw new ApiException('Choose the employee this account belongs to.', 'BAD_VALUE', 422);
            if (! $a && HouseAccount::where('staff_id', $staffId)->exists()) {
                throw new ApiException($emp->name.' already has a staff account.', 'ACCOUNT_EXISTS', 409);
            }
            $name = $name !== '' ? $name : $emp->name;
        }
        if ($name === '') {
            throw new ApiException('Give the account a name.', 'BAD_VALUE', 422);
        }
        if (HouseAccount::where('name', $name)->where('kind', $kind)->when($a, fn ($q) => $q->where('id', '!=', $a->id))->exists()) {
            throw new ApiException('An account with that name already exists.', 'NAME_TAKEN', 422);
        }
        $data = ['kind' => $kind, 'name' => mb_substr($name, 0, 100), 'staff_id' => $staffId, 'notes' => isset($in['notes']) ? mb_substr(trim((string) $in['notes']), 0, 300) : $a?->notes,
            'debt_limit' => isset($in['debt_limit']) && $in['debt_limit'] !== '' && $in['debt_limit'] !== null ? TotalsService::cents((string) $in['debt_limit']) / 100 : ($a && ! array_key_exists('debt_limit', $in) ? $a->debt_limit : null),
            'is_active' => array_key_exists('is_active', $in) ? (bool) $in['is_active'] : ($a?->is_active ?? true)];
        $a = $a ? tap($a)->update($data) : HouseAccount::create($data);
        AuditLogger::log(AuditEvents::HOUSE_ACCOUNT_SAVED, null, ['account' => $a->name, 'kind' => $a->kind, 'active' => $a->is_active], $auth?->id, $by->id, ['entity_type' => 'house_account', 'entity_id' => $a->id]);

        return $a->refresh();
    }

    /** One staff account for every employee who has none. */
    public function createForAllStaff(Staff $by, ?string $pin): int
    {
        $this->assertSetUpHere(null);
        $this->auth->require($by, ['HOUSE_ACCOUNT_MANAGE'], $pin, 'set up house accounts');
        $n = 0;
        foreach (Staff::orderBy('name')->get() as $s) {
            if (! HouseAccount::where('staff_id', $s->id)->exists()) {
                HouseAccount::create(['kind' => 'staff', 'name' => $s->name, 'staff_id' => $s->id, 'is_active' => true]);
                $n++;
            }
        }
        AuditLogger::log(AuditEvents::HOUSE_ACCOUNT_SAVED, null, ['created_staff_accounts' => $n], null, $by->id);

        return $n;
    }

    // ------------------------------------------------------------------ using them

    /**
     * Settles the order's balance (or $amount of it) to the account. Needs an open till shift for $actor, like any payment.
     * $authorized is true when the caller already checked HOUSE_ACCOUNT_CHARGE (closing a till for several orders).
     *
     * @return array{payment: \App\Models\Payment, charged: int, closed: bool}
     */
    public function charge(Staff $actor, Order $order, HouseAccount $acct, ?string $amount, ?string $pin, bool $authorized = false, ?Staff $authBy = null): array
    {
        $by = $authorized ? $authBy : $this->auth->require($actor, ['HOUSE_ACCOUNT_CHARGE'], $pin, 'settle a bill to a house account');
        $closed = false;
        $out = DB::transaction(function () use ($actor, $order, $acct, $amount, $pin, $by, &$closed) {
            $a = HouseAccount::lockForUpdate()->findOrFail($acct->id);
            if (! $a->is_active) {
                throw new ApiException('That account is switched off.', 'ACCOUNT_INACTIVE', 409);
            }
            $o = Order::lockForUpdate()->findOrFail($order->id);
            $balance = $this->ledger->payable($o, $actor);
            $cents = ($amount === null || $amount === '') ? $balance : TotalsService::cents($amount);
            if ($cents <= 0 || $cents > $balance) {
                throw new ApiException('Choose an amount between 0.01 and the balance of '.TotalsService::fmt($balance).'.', 'BAD_VALUE', 422);
            }
            $owed = self::balanceCents($a->id);
            $over = null;
            if ($a->debt_limit !== null && $owed + $cents > TotalsService::cents($a->debt_limit)) {
                $over = $this->auth->require($actor, ['HOUSE_ACCOUNT_MANAGE'], $pin, 'go over an account limit');
            }
            $label = $a->kind === 'staff' ? 'Staff to pay: '.$a->name : ($a->kind === 'complimentary' ? 'Complimentary: '.$a->name : $a->name);
            $p = $this->ledger->record($o, $actor, 'house-account', 'house', $label, $cents, ['house_account_id' => $a->id, 'kind' => $a->kind]);
            HouseAccountEntry::create(['account_id' => $a->id, 'type' => 'charge', 'amount' => $cents / 100, 'order_id' => $o->id, 'payment_id' => $p->id, 'note' => 'Order #'.$o->id,
                'shift_id' => $p->shift_id, 'staff_id' => $actor->id, 'authorized_by_id' => ($over ?? $by)?->id]);
            AuditLogger::log(AuditEvents::HOUSE_CHARGED, $o->id, ['account' => $a->name, 'kind' => $a->kind, 'amount' => TotalsService::fmt($cents), 'balance_after' => TotalsService::fmt($owed + $cents)],
                ($over ?? $by)?->id, $actor->id, ['entity_type' => 'house_account', 'entity_id' => $a->id]);
            $closed = $this->payments->settle($o->refresh(), $actor);

            return ['payment' => $p, 'charged' => $cents];
        });

        return $out + ['closed' => $closed];
    }

    /** An employee (or whoever) pays back what the account owes: taken out of wages, or cash into the till. */
    public function repay(Staff $by, HouseAccount $a, string $amount, string $method, ?string $note, ?string $pin): HouseAccountEntry
    {
        $auth = $this->auth->require($by, ['HOUSE_ACCOUNT_MANAGE'], $pin, 'record a repayment');
        if ($a->kind === self::SURPLUS_KIND) {
            throw new ApiException('This account holds till surpluses. A manager accounts for them in the Back Office.', 'NOT_REPAYABLE', 422);
        }
        if ($a->kind === 'complimentary') {
            throw new ApiException('A complimentary account is not repaid.', 'NOT_REPAYABLE', 422);
        }
        if (! in_array($method, ['payroll', 'cash'], true)) {
            throw new ApiException('Choose payroll deduction or cash.', 'BAD_VALUE', 422);
        }
        $cents = TotalsService::cents($amount);
        if ($cents <= 0) {
            throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
        }

        return DB::transaction(function () use ($by, $a, $cents, $method, $note, $auth) {
            $acct = HouseAccount::lockForUpdate()->findOrFail($a->id);
            $owed = self::balanceCents($acct->id);
            if ($cents > $owed) {
                throw new ApiException('The account only owes '.TotalsService::fmt($owed).'.', 'AMOUNT_EXCEEDS_BALANCE', 422);
            }
            $shift = null;
            if ($method === 'cash') {
                $shift = $this->till->ensure($by->id);
                CashMovement::create(['shift_id' => $shift->id, 'type' => 'deposit', 'amount' => $cents / 100, 'reason' => mb_substr('Repayment: '.$acct->name, 0, 250), 'staff_id' => $by->id]);
            }
            $e = HouseAccountEntry::create(['account_id' => $acct->id, 'type' => 'repayment', 'amount' => $cents / 100, 'method' => $method, 'note' => $note ? mb_substr(trim($note), 0, 250) : null,
                'shift_id' => $shift?->id, 'staff_id' => $by->id, 'authorized_by_id' => $auth?->id]);
            AuditLogger::log(AuditEvents::HOUSE_REPAID, null, ['account' => $acct->name, 'amount' => TotalsService::fmt($cents), 'method' => $method, 'balance_after' => TotalsService::fmt($owed - $cents)],
                $auth?->id, $by->id, ['entity_type' => 'house_account', 'entity_id' => $acct->id]);

            return $e;
        });
    }

    /** @return array<string, mixed> */
    public function statement(HouseAccount $a): array
    {
        $run = 0;
        $rows = HouseAccountEntry::where('account_id', $a->id)->orderBy('id')->get()->map(function ($e) use (&$run) {
            $run += (int) round($e->amount * 100) * ($e->type === 'charge' ? 1 : -1);

            return ['id' => $e->id, 'type' => $e->type, 'amount' => number_format((float) $e->amount, 2, '.', ''), 'order_id' => $e->order_id, 'method' => $e->method, 'note' => $e->note,
                'at' => $e->created_at?->toIso8601String(), 'balance' => TotalsService::fmt($run)];
        })->reverse()->values()->all();

        return ['account' => self::present($a), 'entries' => $rows];
    }
}
