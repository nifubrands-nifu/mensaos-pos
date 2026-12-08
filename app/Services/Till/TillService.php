<?php

namespace App\Services\Till;

use App\Exceptions\ApiException;
use App\Models\CashMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Staff;
use App\Models\TillShift;
use App\Models\TillShiftCount;
use App\Services\Attendance\AttendanceService;
use App\Services\AuditLogger;
use App\Services\Orders\Authorization;
use App\Services\Orders\TotalsService;
use App\Support\AuditEvents;
use App\Services\Sync\SyncConfig;
use Illuminate\Support\Facades\DB;

/**
 * Cash register shifts. A cashier has at most one open shift, opened on purpose with an opening amount and a comment.
 * Until it is open nothing that touches money works (payments, refunds, cash movements); ordering and firing are free.
 * Closing needs every open order dealt with: carried to the next shift or settled to the server's staff account. Every payment and refund is stamped with the shift it happened in. Expected cash is
 *   opening float + cash payments + deposits - withdrawals - cash refunds,
 * and closing compares it with what the cashier counted. The count is blind: the cashier is never shown the expected cash. A count that does not match
 * is refused twice (MAX_COUNTS = 3 entries in all); the last entry is final and the shift closes as exact, short or over. A shortage is charged to the
 * cashier's staff account at once and a surplus goes to "Money to be accounted for". Amounts are cents inside, "12.50" strings outside.
 */
class TillService
{
    public const MAX_COUNTS = 3;

    public function __construct(private readonly Authorization $auth) {}

    public function current(int $staffId): ?TillShift
    {
        return TillShift::where('cashier_id', $staffId)->where('status', 'open')->orderByDesc('id')->first();
    }

    /** The cashier's open shift; throws when there is none. Everything that takes or pays out money goes through this. */
    /** Asks the Back Office which of this shift's ticket orders were refunded since, and takes them out of the shift. Quiet when it cannot be reached. */
    public function refreshTicketRefunds(int $shiftId): void
    {
        $rows = \Illuminate\Support\Facades\DB::table('shift_ticket_sales')->where('shift_id', $shiftId)->whereNull('refunded_at')->pluck('order_number')->all();
        if (! $rows || ! config('pos.sync.url') || ! config('pos.sync.token')) {
            return;
        }
        try {
            $st = app(\App\Services\Sync\BoTickets::class)->orderStatuses($rows);
            $gone = array_keys(array_filter($st, fn ($v) => $v === 'refunded'));
            $gone && \Illuminate\Support\Facades\DB::table('shift_ticket_sales')->whereIn('order_number', $gone)->update(['refunded_at' => now()]);
        } catch (\Throwable) {
        }
    }

    /**
     * The shift a bill is settled into, and who may settle it. The cashier is whoever settles the first order of the shift (a manager or owner settling
     * does not become the cashier); they stay cashier until they are changed or clock out. Anyone else is refused, unless the Back Office allows more
     * cashiers (settle_extra) or they are a manager / owner allowed to settle (settle_override). Someone with no shift of their own settles into the
     * open shift of the till.
     */
    public function settleShift(Staff $staff): TillShift
    {
        $shift = $this->current($staff->id) ?? TillShift::where('status', 'open')->orderByDesc('id')->first()
            ?? throw new ApiException('There is no open till shift. Open one, with its opening amount, before taking payments.', 'NO_OPEN_SHIFT', 409, ['shift_required' => true]);
        if ($staff->settle_override || $staff->isManager()) {
            return $shift;
        }
        $rec = $shift->cashier_staff_id;
        if (! $rec) {
            TillShift::whereKey($shift->id)->whereNull('cashier_staff_id')->update(['cashier_staff_id' => $staff->id]);
            $shift->refresh();
            $rec = $shift->cashier_staff_id;
            $rec && AuditLogger::log(AuditEvents::TILL_CASHIER_SET, null, ['shift_id' => $shift->id, 'cashier_of_record' => $staff->name], $staff->id, $staff->id, ['entity_type' => 'till_shift', 'entity_id' => $shift->id]);
        }
        if ((int) $rec === (int) $staff->id || $staff->settle_extra) {
            return $shift;
        }
        throw new ApiException(((string) Staff::find($rec)?->name ?: 'Another cashier').' is the cashier on this shift and settles the bills. Ask them, or a manager, or have the Back Office allow more cashiers.', 'NOT_THE_CASHIER', 403);
    }

    /** A person who clocks out stops being the cashier; the next cashier to settle an order takes over. */
    public function releaseCashier(int $staffId): void
    {
        TillShift::where('status', 'open')->where('cashier_staff_id', $staffId)->update(['cashier_staff_id' => null]);
    }

    public function ensure(int $staffId): TillShift
    {
        return $this->current($staffId) ?? throw new ApiException('You have no open till shift. Open one, with your opening amount, before taking payments or moving cash.', 'NO_OPEN_SHIFT', 409, ['shift_required' => true]);
    }

    /** Opens the cashier's shift with an opening amount (cash in the drawer to start with) and a comment saying what it is. */
    public function open(Staff $staff, ?string $amount, ?string $comment, ?string $pin): array
    {
        $by = $this->auth->require($staff, ['CASH_OPEN_TILL'], $pin, 'open the till');
        $raw = trim((string) $amount);
        if ($raw !== '' && ! is_numeric($raw)) {
            throw new ApiException('Enter the opening amount as a number.', 'BAD_VALUE', 422);
        }
        $cents = $raw === '' ? 0 : TotalsService::cents($raw);
        if ($cents < 0) {
            throw new ApiException('The opening amount cannot be negative.', 'BAD_VALUE', 422);
        }
        $comment = trim((string) $comment);
        if ($cents > 0 && mb_strlen($comment) < 3) {
            throw new ApiException('Say what the opening amount is (a float, change fund, carried over...).', 'REASON_REQUIRED', 422);
        }

        $shift = DB::transaction(function () use ($staff, $cents, $comment, $by) {
            if (TillShift::where('cashier_id', $staff->id)->where('status', 'open')->lockForUpdate()->exists()) {
                throw new ApiException('You already have an open till shift.', 'SHIFT_ALREADY_OPEN', 409);
            }
            $shift = TillShift::create(['cashier_id' => $staff->id, 'status' => 'open', 'opening_float' => $cents / 100, 'opened_at' => now(),
                'open_note' => $comment !== '' ? mb_substr($comment, 0, 250) : null, 'opened_by_id' => ($by ?? $staff)->id]);
            AuditLogger::log(AuditEvents::TILL_OPENED, null, ['shift_id' => $shift->id, 'opening_amount' => TotalsService::fmt($cents), 'comment' => $comment],
                $by?->id, $staff->id, ['entity_type' => 'till_shift', 'entity_id' => $shift->id]);

            return $shift;
        });

        return $this->summary($shift);
    }

    /**
     * Open orders that stop this shift closing, each with the server responsible. A server sees their own; someone who may see
     * every order (manager, F_AOT) sees the whole venue's. Empty orders don't count, and neither do orders already carried
     * over from this very shift.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingOrders(Staff $closer, TillShift $shift): array
    {
        $q = Order::query()->with(['waiter:id,name', 'table:id,label'])->whereIn('status', Order::LIVE)->orderBy('opened_at')
            ->where(fn ($w) => $w->whereNull('carried_from_shift_id')->orWhere('carried_from_shift_id', '!=', $shift->id));
        if (! ($closer->isManager() || $closer->hasPermission('F_AOT'))) {
            $q->where('waiter_id', $closer->id);
        }
        $totals = app(TotalsService::class);
        $payments = app(\App\Services\Payments\PaymentService::class);
        $house = app(\App\Services\Service\HouseAccountService::class);
        $out = [];
        foreach ($q->get() as $o) {
            $lines = OrderItem::where('order_id', $o->id)->where('is_modifier', false)->where('is_comment', false);
            if (! (clone $lines)->exists()) {
                continue;
            }
            $label = $o->table?->label ? 'Table '.$o->table->label : ($o->tab_name ? 'Tab '.$o->tab_name : ucfirst(str_replace('_', ' ', (string) $o->order_type)));
            $out[] = [
                'order_id' => $o->id, 'label' => $label, 'type' => $o->order_type, 'waiter_id' => $o->waiter_id, 'waiter' => $o->waiter?->name,
                'status' => $o->status, 'total' => TotalsService::fmt(TotalsService::cents($totals->forOrder($o)['total'])),
                'balance' => $payments->summary($o)['balance'], 'minutes_open' => max(0, (int) $o->opened_at->diffInMinutes(now())),
                'unsent' => (clone $lines)->where('status', OrderItem::NEW)->exists(), 'has_staff_account' => (bool) ($o->waiter_id && $house->staffAccountFor((int) $o->waiter_id)),
            ];
        }

        return $out;
    }

    /**
     * Deals with open orders before closing. Each entry {order_id, action: carry|staff}. "carry" moves the order to the next shift
     * (SHIFT_CARRY_ORDERS); "staff" settles it to the responsible server's staff account (HOUSE_ACCOUNT_CHARGE). One permission check
     * per kind of action covers the batch; a failing order is reported and the rest carry on.
     *
     * @param  list<array{order_id: int, action: string}>  $actions
     * @return list<array<string, mixed>>
     */
    public function resolveOrders(Staff $staff, array $actions, ?string $pin): array
    {
        $shift = $this->ensure($staff->id);
        $allowed = collect($this->pendingOrders($staff, $shift))->keyBy('order_id');
        $kinds = collect($actions)->pluck('action')->unique();
        $carryBy = $kinds->contains('carry') ? $this->auth->require($staff, ['SHIFT_CARRY_ORDERS'], $pin, 'carry open orders to the next shift') : null;
        $staffBy = $kinds->contains('staff') ? $this->auth->require($staff, ['HOUSE_ACCOUNT_CHARGE'], $pin, 'settle orders to staff accounts') : null;
        $house = app(\App\Services\Service\HouseAccountService::class);

        $results = [];
        foreach ($actions as $a) {
            $id = (int) ($a['order_id'] ?? 0);
            $act = (string) ($a['action'] ?? '');
            $row = $allowed->get($id);
            $res = ['order_id' => $id, 'action' => $act, 'ok' => false, 'label' => $row['label'] ?? '#'.$id, 'waiter' => $row['waiter'] ?? null];
            try {
                if (! $row) {
                    throw new ApiException('That order is not waiting on this shift.', 'NOT_PENDING', 409);
                }
                $order = Order::findOrFail($id);
                if ($act === 'carry') {
                    $order->update(['carried_from_shift_id' => $shift->id, 'carried_at' => now()]);
                    AuditLogger::log(AuditEvents::ORDER_CARRIED, $order->id, ['shift_id' => $shift->id, 'waiter_id' => $order->waiter_id], $carryBy?->id, $staff->id);
                } elseif ($act === 'staff') {
                    $acct = $order->waiter_id ? $house->staffAccountFor((int) $order->waiter_id) : null;
                    if (! $acct) {
                        throw new ApiException(($row['waiter'] ?? 'The server').' has no staff account. Set it up under House accounts.', 'NO_STAFF_ACCOUNT', 409);
                    }
                    $house->charge($staff, $order, $acct, null, $pin, true, $staffBy);
                } else {
                    throw new ApiException('Choose carry or staff to pay.', 'BAD_VALUE', 422);
                }
                $res['ok'] = true;
            } catch (ApiException $e) {
                $res['error'] = $e->getMessage();
                $res['code'] = $e->errorCode ?? null;
            }
            $results[] = $res;
        }

        return $results;
    }

    /** Orders carried over from an earlier shift that are still open (shown on the till so the next cashier sees them). */
    public function carriedOrders(Staff $staff): array
    {
        $q = Order::query()->with(['waiter:id,name', 'table:id,label'])->whereIn('status', Order::LIVE)->whereNotNull('carried_from_shift_id');
        if (! ($staff->isManager() || $staff->hasPermission('F_AOT'))) {
            $q->where('waiter_id', $staff->id);
        }

        return $q->orderBy('opened_at')->get()->map(fn ($o) => [
            'order_id' => $o->id, 'waiter' => $o->waiter?->name,
            'label' => $o->table?->label ? 'Table '.$o->table->label : ($o->tab_name ? 'Tab '.$o->tab_name : ucfirst(str_replace('_', ' ', (string) $o->order_type))),
        ])->all();
    }

    /** @return array<string, mixed> */
    public function summary(TillShift $s, bool $hideExpected = false): array
    {
        $pay = Payment::where('shift_id', $s->id)->where('status', Payment::SUCCEEDED)->get();
        $byMethod = [];
        foreach ($pay->groupBy('tender_label') as $label => $rows) {
            $byMethod[] = ['label' => $label, 'count' => $rows->count(), 'amount' => TotalsService::fmt($this->cents($rows->sum('amount')))];
        }
        $this->refreshTicketRefunds($s->id);
        $tk = \Illuminate\Support\Facades\DB::table('shift_ticket_sales')->where('shift_id', $s->id)->whereNull('refunded_at')->get();
        foreach ($tk->groupBy('method') as $m => $rows) {
            $byMethod[] = ['label' => 'Event tickets ('.ucfirst((string) $m).')', 'count' => $rows->count(), 'amount' => TotalsService::fmt($this->cents($rows->sum('amount')))];
        }
        $ticketCash = $this->cents($tk->where('method', 'cash')->sum('amount'));
        $cashSales = $this->cents($pay->where('method', 'cash')->sum('amount')) + $ticketCash;
        $mv = CashMovement::where('shift_id', $s->id)->get();
        $dep = $this->cents($mv->where('type', 'deposit')->sum('amount'));
        $wd = $this->cents($mv->where('type', 'withdrawal')->sum('amount'));
        $refunds = Refund::where('shift_id', $s->id)->where('status', 'succeeded')->get();
        $cashRefunds = $this->cents($refunds->where('method', 'cash')->sum('amount'));
        $float = $this->cents($s->opening_float);
        $expected = $s->isOpen() ? $float + $cashSales + $dep - $wd - $cashRefunds : $this->cents($s->expected_cash);

        return [
            'id' => $s->id, 'status' => $s->status, 'cashier_id' => $s->cashier_id,
            'cashier' => Staff::find($s->cashier_staff_id ?: ($s->cashier_staff_id === null && $s->closed_at ? $s->cashier_id : 0))?->name,
            'opened_at' => $s->opened_at?->toIso8601String(), 'closed_at' => $s->closed_at?->toIso8601String(),
            'opening_float' => TotalsService::fmt($float), 'open_note' => $s->open_note,
            'opened_by' => Staff::find($s->opened_by_id ?: $s->cashier_id)?->name,
            'sales_total' => TotalsService::fmt($this->cents($pay->sum('amount')) + $this->cents($tk->sum('amount'))),
            'sales_count' => $pay->count() + $tk->count(),
            'ticket_sales' => TotalsService::fmt($this->cents($tk->sum('amount'))),
            'by_method' => $byMethod,
            'cash_sales' => TotalsService::fmt($cashSales),
            'deposits' => TotalsService::fmt($dep), 'withdrawals' => TotalsService::fmt($wd),
            'no_sales' => $mv->where('type', 'no_sale')->count(),
            'refunds_total' => TotalsService::fmt($this->cents($refunds->sum('amount'))),
            'cash_refunds' => TotalsService::fmt($cashRefunds),
            'expected_cash' => $hideExpected && $s->isOpen() ? null : TotalsService::fmt($expected),
            'counted_cash' => $s->counted_cash !== null ? TotalsService::fmt($this->cents($s->counted_cash)) : null,
            'variance' => $s->variance !== null ? TotalsService::fmt($this->cents($s->variance, true)) : null,
            'note' => $s->note, 'count_result' => $s->count_result, 'count_attempts' => (int) $s->count_attempts, 'counts' => $this->counts($s),
            'movements' => $mv->sortByDesc('id')->take(20)->map(fn ($m) => [
                'type' => $m->type, 'type_name' => $m->type_name, 'reference' => $m->reference, 'amount' => number_format((float) $m->amount, 2, '.', ''), 'reason' => $m->reason, 'at' => $m->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return list<array{attempt: int, amount: string, at: ?string}> every entry of the closing count, in order */
    public function counts(TillShift $s): array
    {
        return TillShiftCount::where('shift_id', $s->id)->orderBy('attempt')->get()->map(fn ($c) => ['attempt' => (int) $c->attempt, 'amount' => number_format((float) $c->amount, 2, '.', ''), 'at' => $c->created_at?->toIso8601String()])->all();
    }

    /** Cash in the drawer right now, in cents. */
    public function expectedCents(TillShift $s): int
    {
        return TotalsService::cents($this->summary($s)['expected_cash']);
    }

    public function movement(Staff $staff, string $type, ?string $amount, ?string $reason, ?string $pin, ?string $typeCode = null, ?string $reference = null): array
    {
        $codes = $type === 'no_sale' ? ['CASH_NO_SALE'] : ['CASH_MOVEMENT'];
        $by = $this->auth->require($staff, $codes, $pin, $type === 'no_sale' ? 'open the drawer without a sale' : 'move cash');
        $cents = $type === 'no_sale' ? 0 : TotalsService::cents($amount ?? '0');
        if ($type !== 'no_sale' && $cents <= 0) {
            throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
        }
        $reason = trim((string) $reason);
        $reference = trim((string) $reference);
        // Once the back office defines movement types for this direction, one of them must be chosen and its rules followed.
        $def = null;
        if ($type !== 'no_sale') {
            $dir = $type === 'deposit' ? 'in' : 'out';
            $offered = array_values(array_filter(SyncConfig::movementTypes(), fn ($t) => $t['direction'] === $dir));
            if ($offered) {
                $def = collect($offered)->firstWhere('code', trim((string) $typeCode));
                if (! $def) {
                    throw new ApiException('Choose what this '.($dir === 'in' ? 'deposit' : 'withdrawal').' is for.', 'MOVEMENT_TYPE_REQUIRED', 422);
                }
            }
        }
        if (($type === 'withdrawal' || $type === 'no_sale' || ($def['requires_reason'] ?? false)) && mb_strlen($reason) < 3) {
            throw new ApiException('A reason is required.', 'REASON_REQUIRED', 422);
        }
        if (($def['requires_reference'] ?? false) && $reference === '') {
            throw new ApiException('A reference is required for '.$def['name'].'.', 'REFERENCE_REQUIRED', 422);
        }
        if ($def['requires_approval'] ?? false) {
            $by = $this->auth->requireManager($staff, $pin, 'approve '.$def['name']) ?? $by;
        }

        $shift = DB::transaction(function () use ($staff, $type, $cents, $reason, $by, $def, $reference) {
            $shift = TillShift::lockForUpdate()->find($this->ensure($staff->id)->id);
            if ($type === 'withdrawal' && $cents > $this->expectedCents($shift)) {
                throw new ApiException('There is only '.TotalsService::fmt($this->expectedCents($shift)).' in the till.', 'WITHDRAW_EXCEEDS_CASH', 422);
            }
            CashMovement::create(['shift_id' => $shift->id, 'type' => $type, 'amount' => $cents / 100, 'reason' => mb_substr($reason, 0, 250) ?: null, 'staff_id' => $staff->id, 'authorized_by_id' => $by?->id,
                'type_code' => $def['code'] ?? null, 'type_name' => $def['name'] ?? null, 'reference' => $reference !== '' ? mb_substr($reference, 0, 100) : null]);
            AuditLogger::log(match ($type) {
                'deposit' => AuditEvents::CASH_DEPOSIT, 'withdrawal' => AuditEvents::CASH_WITHDRAWAL, default => AuditEvents::CASH_NO_SALE,
            }, null, ['shift_id' => $shift->id, 'amount' => TotalsService::fmt($cents), 'reason' => $reason],
                $by?->id, $staff->id, ['entity_type' => 'till_shift', 'entity_id' => $shift->id]);

            return $shift;
        });

        $out = $this->summary($shift->refresh());
        // A no-sale only has a point if the drawer really opens, and the cashier is told whether it did.
        if ($type === 'no_sale') {
            $out['drawer'] = app(\App\Services\Devices\DeviceService::class)->openDrawer($staff->id, null, 'no_sale');
        } else {
            // Cash put in or taken out: the cashier needs the drawer open to do it
            try {
                $out['drawer'] = app(\App\Services\Devices\DeviceService::class)->openDrawer($staff->id, null, 'movement');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /**
     * Takes one entry of the closing count. A match closes the shift as exact. A miss is refused until the third entry, which is final.
     * The answer says whether the shift closed, and never says by how much a refused count was off.
     */
    public function close(Staff $staff, string $counted, ?string $note, ?string $pin): array
    {
        $open = app(\App\Services\Delivery\DeliveryService::class)->blockingTillClose($staff->id);
        if ($open) {
            throw new ApiException(count($open).' delivery '.(count($open) === 1 ? 'order is' : 'orders are').' not settled yet. Close or cancel '.(count($open) === 1 ? 'it' : 'them').' on the Delivery screen before closing the till.', 'DELIVERY_OPEN', 409, ['orders' => $open]);
        }
        $by = $this->auth->require($staff, ['CASH_CLOSE_TILL'], $pin, 'close the till');
        $r = $this->closeShift($staff, $counted, $note, $by, null);

        return $this->closeAnswer($r);
    }

    /** @param array{shift: TillShift, final: bool, attempt: int} $r */
    private function closeAnswer(array $r, bool $hide = true): array
    {
        $left = max(0, self::MAX_COUNTS - $r['attempt']);

        return $this->summary($r['shift']->refresh(), $hide && ! $r['final']) + ['closed' => $r['final'], 'recount' => ! $r['final'], 'attempts_used' => $r['attempt'], 'attempts_left' => $r['final'] ? 0 : $left,
            'message' => $r['final'] ? null : 'The amount does not match what the till should hold. Count the cash again carefully. '.($left === 1 ? 'This is your last entry and it will be final.' : "You have $left entries left.")];
    }

    /** Hands the till to another clocked-in cashier: closes this shift with a count, opens theirs with that count as the float. */
    public function handover(Staff $staff, int $toId, string $counted, ?string $note, ?string $pin): array
    {
        $open = app(\App\Services\Delivery\DeliveryService::class)->blockingTillClose($staff->id);
        if ($open) {
            throw new ApiException(count($open).' delivery '.(count($open) === 1 ? 'order is' : 'orders are').' not settled yet. Close or cancel '.(count($open) === 1 ? 'it' : 'them').' on the Delivery screen before closing the till.', 'DELIVERY_OPEN', 409, ['orders' => $open]);
        }
        $by = $this->auth->require($staff, ['CASH_CHANGE_CASHIER'], $pin, 'hand the till to another cashier');
        $to = Staff::find($toId);
        if (! $to || $to->id === $staff->id) {
            throw new ApiException('Choose another cashier.', 'BAD_VALUE', 422);
        }
        if (! app(AttendanceService::class)->hasActiveSession($to->id)) {
            throw new ApiException($to->name.' is not clocked in.', 'CASHIER_NOT_CLOCKED_IN', 409);
        }
        if ($this->current($to->id)) {
            throw new ApiException($to->name.' already has an open till. They must close it first.', 'SHIFT_ALREADY_OPEN', 409);
        }
        $r = DB::transaction(function () use ($staff, $to, $counted, $note, $by) {
            $r = $this->closeShift($staff, $counted, $note, $by, $to->id);
            if (! $r['final']) {
                return $r;
            }
            $closed = $r['shift'];
            TillShift::create(['cashier_id' => $to->id, 'cashier_staff_id' => $to->id, 'status' => 'open', 'opening_float' => $closed->counted_cash, 'opened_at' => now(),
                'open_note' => 'Handed over from '.$staff->name, 'opened_by_id' => $staff->id]);
            AuditLogger::log(AuditEvents::TILL_HANDOVER, null, ['from' => $staff->id, 'to' => $to->id, 'counted' => TotalsService::fmt($this->cents($closed->counted_cash))],
                $by?->id, $staff->id, ['entity_type' => 'till_shift', 'entity_id' => $closed->id]);

            return $r;
        });

        return $this->closeAnswer($r);
    }

    /** @return array{shift: TillShift, final: bool, attempt: int} */
    private function closeShift(Staff $staff, string $counted, ?string $note, ?Staff $by, ?int $handedTo): array
    {
        $cents = TotalsService::cents($counted);
        if (! is_numeric($counted) || $cents < 0) {
            throw new ApiException('Enter the cash you counted.', 'BAD_VALUE', 422);
        }

        return DB::transaction(function () use ($staff, $cents, $note, $by, $handedTo) {
            $open = $this->current($staff->id) ?? throw new ApiException('You have no open till shift.', 'NO_OPEN_SHIFT', 409);
            $shift = TillShift::lockForUpdate()->find($open->id);
            if (Payment::where('shift_id', $shift->id)->where('status', Payment::PENDING)->exists()) {
                throw new ApiException('A payment from this shift is still waiting for the guest. Finish or cancel it first.', 'PAYMENT_PENDING', 409);
            }
            $pending = $this->pendingOrders($staff, $shift);
            if ($pending) {
                $n = count($pending);
                throw new ApiException($n.' open order'.($n === 1 ? '' : 's').' must be carried over or settled before the till can close.', 'OPEN_ORDERS', 409, ['pending' => $pending]);
            }
            $attempt = TillShiftCount::where('shift_id', $shift->id)->count() + 1;
            TillShiftCount::create(['shift_id' => $shift->id, 'attempt' => $attempt, 'amount' => $cents / 100, 'staff_id' => $staff->id]);
            $expected = $this->expectedCents($shift);
            AuditLogger::log(AuditEvents::TILL_COUNT, null, ['shift_id' => $shift->id, 'attempt' => $attempt, 'entered' => TotalsService::fmt($cents), 'matched' => $cents === $expected],
                $by?->id, $staff->id, ['entity_type' => 'till_shift', 'entity_id' => $shift->id]);
            if ($cents !== $expected && $attempt < self::MAX_COUNTS) {
                $shift->update(['count_attempts' => $attempt]);

                return ['shift' => $shift->refresh(), 'final' => false, 'attempt' => $attempt];
            }
            $variance = $cents - $expected;
            $result = $variance === 0 ? 'exact' : ($variance < 0 ? 'short' : 'over');
            $shift->update(['status' => 'closed', 'closed_at' => now(), 'expected_cash' => $expected / 100, 'counted_cash' => $cents / 100, 'variance' => $variance / 100, 'count_result' => $result, 'count_attempts' => $attempt,
                'closed_by_id' => $staff->id, 'handed_to_id' => $handedTo, 'note' => $note ? mb_substr(trim($note), 0, 250) : null]);
            if ($variance !== 0) {
                $house = app(\App\Services\Service\HouseAccountService::class);
                $entry = $variance < 0 ? $house->chargeShortage($shift, abs($variance)) : $house->holdSurplus($shift, $variance);
                $shift->update(['variance_entry_id' => $entry->id]);
            }
            AuditLogger::log(AuditEvents::TILL_CLOSED, null, ['shift_id' => $shift->id, 'expected' => TotalsService::fmt($expected), 'counted' => TotalsService::fmt($cents), 'variance' => ($variance < 0 ? '-' : '').TotalsService::fmt(abs($variance)), 'result' => $result, 'attempts' => $attempt],
                $by?->id, $staff->id, ['entity_type' => 'till_shift', 'entity_id' => $shift->id]);

            return ['shift' => $shift->refresh(), 'final' => true, 'attempt' => $attempt];
        });
    }

    private function cents(mixed $v, bool $signed = false): int
    {
        return (int) round(((float) $v) * 100);
    }
}
