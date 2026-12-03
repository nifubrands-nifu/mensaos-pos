<?php

namespace App\Services\Service;

use App\Exceptions\ApiException;
use App\Models\CashMovement;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationPayment;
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
 * Advance payments on a booking. The ledger (reservation_payments) is the truth:
 *   deposit  money received from the guest (cash goes into the till; card, mobile and bank need the slip or reference)
 *   applied  spent on the guest's bill: a succeeded `deposit` payment on the order, which can close it
 *   refund   money given back: needs REFUND (or a manager's PIN) and a reason, and only once the booking is finished
 * Balance = deposits - applied - refunds. If the bill is bigger the guest tops up the rest the usual way; if it is smaller
 * the leftover is refunded.
 */
class DepositService
{
    public const METHODS = ['cash' => 'Cash', 'card' => 'Card', 'mobile_money' => 'Mobile money', 'bank' => 'Bank transfer', 'other' => 'Other'];

    public function __construct(private readonly Authorization $auth, private readonly TillService $till, private readonly LedgerPayments $ledger, private readonly PaymentService $payments) {}

    public static function balanceCents(int $reservationId): int
    {
        $rows = ReservationPayment::where('reservation_id', $reservationId)->get(['type', 'amount']);
        $c = fn (string $t) => (int) round($rows->where('type', $t)->sum('amount') * 100);

        return $c('deposit') - $c('applied') - $c('refund') - $c('forfeit');       // forfeit: the Back Office kept it
    }

    /** @return array<string, mixed> */
    public static function summary(Reservation $r): array
    {
        $rows = ReservationPayment::where('reservation_id', $r->id)->orderBy('id')->get();
        $c = fn (string $t) => (int) round($rows->where('type', $t)->sum('amount') * 100);

        return [
            'received' => TotalsService::fmt($c('deposit')), 'applied' => TotalsService::fmt($c('applied')), 'refunded' => TotalsService::fmt($c('refund')),
            'balance' => TotalsService::fmt($c('deposit') - $c('applied') - $c('refund') - $c('forfeit')),
            'entries' => $rows->map(fn ($e) => [
                'id' => $e->id, 'type' => $e->type, 'amount' => number_format((float) $e->amount, 2, '.', ''), 'method' => $e->method,
                'method_label' => self::METHODS[$e->method] ?? $e->method, 'reference' => $e->reference, 'reason' => $e->reason,
                'order_id' => $e->order_id, 'at' => $e->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function take(Staff $staff, Reservation $r, string $amount, string $method, ?string $reference, ?string $key): ReservationPayment
    {
        if ($key && ($dup = ReservationPayment::where('idempotency_key', $key)->first())) {
            return $dup;
        }
        if (! isset(self::METHODS[$method])) {
            throw new ApiException('Choose how the deposit was paid.', 'BAD_VALUE', 422);
        }
        $cents = TotalsService::cents($amount);
        if ($cents <= 0) {
            throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
        }
        $reference = trim((string) $reference);
        if ($method !== 'cash' && mb_strlen($reference) < 3) {
            throw new ApiException('Enter the '.($method === 'card' ? 'card slip' : 'payment').' reference for this deposit.', 'REFERENCE_REQUIRED', 422);
        }

        return DB::transaction(function () use ($staff, $r, $cents, $method, $reference, $key) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, ['booked', 'seated'], true)) {
                throw new ApiException('A deposit can only be taken on a booking that is coming or seated.', 'RESERVATION_LOCKED', 409);
            }
            $shift = $this->till->ensure($staff->id);
            if ($method === 'cash') {
                CashMovement::create(['shift_id' => $shift->id, 'type' => 'deposit', 'amount' => $cents / 100, 'reason' => mb_substr('Booking deposit: '.$r->customer_name, 0, 250), 'staff_id' => $staff->id]);
            }
            $e = ReservationPayment::create(['reservation_id' => $r->id, 'type' => 'deposit', 'amount' => $cents / 100, 'method' => $method, 'reference' => $reference ?: null,
                'shift_id' => $shift->id, 'staff_id' => $staff->id, 'idempotency_key' => $key]);
            $this->sync($r);
            AuditLogger::log(AuditEvents::DEPOSIT_TAKEN, $r->order_id, ['reservation_id' => $r->id, 'amount' => TotalsService::fmt($cents), 'method' => $method, 'reference' => $reference ?: null],
                null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

            return $e;
        });
    }

    public function refund(Staff $staff, Reservation $r, string $amount, string $method, string $reason, ?string $pin, ?string $key): ReservationPayment
    {
        if ($key && ($dup = ReservationPayment::where('idempotency_key', $key)->first())) {
            return $dup;
        }
        $by = $this->auth->require($staff, ['REFUND'], $pin, 'refund a booking deposit');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new ApiException('A reason is required.', 'REASON_REQUIRED', 422);
        }
        if (! in_array($method, ['cash', 'manual'], true)) {
            throw new ApiException('Choose cash from the till, or refunded outside the POS.', 'BAD_VALUE', 422);
        }

        return DB::transaction(function () use ($staff, $r, $amount, $method, $reason, $by, $key) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            $order = $r->order_id ? Order::find($r->order_id) : null;
            $finished = in_array($r->status, ['canceled', 'completed'], true) || ($order && ! $order->isLive());
            if (! $finished) {
                throw new ApiException($r->status === 'seated'
                    ? 'The guests are still being served. Settle their bill first; what is left over can then be refunded.'
                    : 'Cancel the booking first, then refund the deposit.', 'DEPOSIT_IN_USE', 409);
            }
            $cents = TotalsService::cents($amount);
            $left = self::balanceCents($r->id);
            if ($cents <= 0) {
                throw new ApiException('Enter an amount above zero.', 'BAD_VALUE', 422);
            }
            if ($cents > $left) {
                throw new ApiException('Only '.TotalsService::fmt($left).' of the deposit is left to refund.', 'AMOUNT_EXCEEDS_REFUNDABLE', 422);
            }
            $shift = $this->till->ensure($staff->id);
            if ($method === 'cash') {
                if ($cents > $this->till->expectedCents($shift)) {
                    throw new ApiException('There is only '.TotalsService::fmt($this->till->expectedCents($shift)).' in the till.', 'WITHDRAW_EXCEEDS_CASH', 422);
                }
                CashMovement::create(['shift_id' => $shift->id, 'type' => 'withdrawal', 'amount' => $cents / 100, 'reason' => mb_substr('Deposit refund: '.$r->customer_name, 0, 250), 'staff_id' => $staff->id, 'authorized_by_id' => $by?->id]);
            }
            $e = ReservationPayment::create(['reservation_id' => $r->id, 'type' => 'refund', 'amount' => $cents / 100, 'method' => $method === 'cash' ? 'cash' : 'other',
                'reason' => mb_substr($reason, 0, 250), 'shift_id' => $shift->id, 'staff_id' => $staff->id, 'authorized_by_id' => $by?->id, 'idempotency_key' => $key]);
            $this->sync($r);
            AuditLogger::log(AuditEvents::DEPOSIT_REFUNDED, $r->order_id, ['reservation_id' => $r->id, 'amount' => TotalsService::fmt($cents), 'method' => $method, 'reason' => $reason],
                $by?->id, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);

            return $e;
        });
    }

    /** The deposit still available for this order's bill, in cents (0 when none). */
    public function availableFor(Order $order): int
    {
        $r = Reservation::where('order_id', $order->id)->first();

        return $r ? max(0, self::balanceCents($r->id)) : 0;
    }

    /**
     * Spends the booking's deposit on the order, up to the balance of the bill. Closes the order if that covers it.
     *
     * @return array{payment: \App\Models\Payment, applied: int, closed: bool}
     */
    public function apply(Order $order, Staff $staff): array
    {
        $closed = false;
        $out = DB::transaction(function () use ($order, $staff, &$closed) {
            $o = Order::lockForUpdate()->findOrFail($order->id);
            $r = Reservation::lockForUpdate()->where('order_id', $o->id)->first();
            $avail = $r ? self::balanceCents($r->id) : 0;
            if (! $r || $avail <= 0) {
                throw new ApiException('There is no deposit left for this order.', 'NO_DEPOSIT', 409);
            }
            $cents = min($avail, $this->ledger->payable($o, $staff));
            $p = $this->ledger->record($o, $staff, 'deposit', 'deposit', 'Advance deposit', $cents, ['reservation_id' => $r->id]);
            ReservationPayment::create(['reservation_id' => $r->id, 'type' => 'applied', 'amount' => $cents / 100, 'order_id' => $o->id, 'payment_id' => $p->id, 'staff_id' => $staff->id]);
            $this->sync($r);
            AuditLogger::log(AuditEvents::DEPOSIT_APPLIED, $o->id, ['reservation_id' => $r->id, 'amount' => TotalsService::fmt($cents), 'left' => TotalsService::fmt($avail - $cents)],
                null, $staff->id, ['entity_type' => 'reservation', 'entity_id' => $r->id]);
            $closed = $this->payments->settle($o->refresh(), $staff);

            return ['payment' => $p, 'applied' => $cents];
        });

        return $out + ['closed' => $closed];
    }

    /** Keeps the booking's `prepaid` figure (what the list shows) equal to the deposit still held. */
    private function sync(Reservation $r): void
    {
        $r->forceFill(['prepaid' => max(0, self::balanceCents($r->id)) / 100])->save();
    }
}
