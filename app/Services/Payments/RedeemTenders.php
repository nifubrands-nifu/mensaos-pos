<?php

namespace App\Services\Payments;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\Payment;
use App\Services\Orders\TotalsService;
use App\Services\Sync\BoTickets;

/**
 * Payment types that spend value which already exists: an event-ticket voucher (the Back Office holds its value), a coupon, or a member's
 * loyalty points (the Back Office holds the points). The cashier types the number; the till asks what it is worth, takes the most the bill
 * can use, and records an ordinary payment. Anything left on the bill is paid another way (cash, M-Pesa, card), as with any part-payment.
 */
class RedeemTenders
{
    public function __construct(private readonly BoTickets $bo) {}

    /** @return array{kind: string, cents: int, note: string, label: string, meta: array<string, mixed>, points?: int} what this number can pay against a bill of $balanceCents */
    public function quote(string $kind, string $ref, int $balanceCents): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            throw new ApiException('Enter the number first.', 'FIELD_REQUIRED', 422);
        }

        return match ($kind) {
            'voucher' => $this->voucher($ref, $balanceCents),
            'coupon' => $this->coupon($ref, $balanceCents),
            'points' => $this->points($ref, $balanceCents),
            default => throw new ApiException('That payment type cannot be checked.', 'BAD_REQUEST', 422),
        };
    }

    private function money(int $c): string
    {
        return number_format($c / 100, 2);
    }

    private function voucher(string $code, int $balance): array
    {
        $v = $this->bo->voucher($code)['voucher'] ?? [];
        $states = ['cancelled' => 'This voucher was cancelled.', 'void' => 'This ticket was refunded.', 'unpaid' => 'This ticket is not paid for.', 'spent' => 'This voucher is already spent.', 'expired' => 'This voucher has expired.'];
        if (($v['state'] ?? '') !== 'ok') {
            throw new ApiException($states[$v['state'] ?? ''] ?? 'That voucher cannot be used.', 'VOUCHER_'.strtoupper((string) ($v['state'] ?? 'INVALID')), 422);
        }
        $left = (int) $v['left_cents'];
        $use = min($left, $balance);

        return ['kind' => 'voucher', 'cents' => $use, 'label' => 'Voucher '.$v['code'], 'meta' => ['redeem' => 'voucher', 'code' => $v['code'], 'left_before_cents' => $left],
            'note' => 'Voucher '.$v['code'].' has '.$this->money($left).'. '.$this->money($use).' goes on this bill'.($use < $balance ? ', '.$this->money($balance - $use).' left to pay by cash, M-Pesa or card.' : '.')];
    }

    private function coupon(string $number, int $balance): array
    {
        $c = Coupon::where('number', $number)->first();
        if (! $c || ! $c->is_active) {
            throw new ApiException('That coupon number is not valid.', 'COUPON_INVALID', 422);
        }
        if ($c->expires_at && $c->expires_at->isPast()) {
            throw new ApiException('That coupon has expired.', 'COUPON_EXPIRED', 422);
        }
        if ($c->max_uses !== null && $this->couponUses($number) >= (int) $c->max_uses) {
            throw new ApiException('That coupon has already been used.', 'COUPON_USED', 409);
        }
        $worth = $c->mode === 'percent' ? (int) floor($balance * min(100, (float) $c->value) / 100) : (int) round(((float) $c->value) * 100);
        $use = min($worth, $balance);

        return ['kind' => 'coupon', 'cents' => $use, 'label' => 'Coupon '.$c->number, 'meta' => ['redeem' => 'coupon', 'code' => $c->number, 'coupon_id' => $c->id],
            'note' => $c->name.': '.$this->money($use).' goes on this bill'.($use < $balance ? ', '.$this->money($balance - $use).' left to pay.' : '.')];
    }

    public function couponUses(string $number): int
    {
        return Payment::where('reference', $number)->where('status', Payment::SUCCEEDED)->where('plugin_id', 'manual')->where('meta', 'like', '%"redeem":"coupon"%')->count();
    }

    private function points(string $ref, int $balance): array
    {
        $m = $this->bo->member($ref);
        if (($m['status'] ?? '') !== 'active') {
            throw new ApiException('This loyalty membership is '.($m['status'] ?? 'not active').'.', 'LOYALTY_INACTIVE', 422);
        }
        $value = (int) ($m['point_value_cents'] ?? 0);
        $pts = (int) ($m['points'] ?? 0);
        $min = max(1, (int) ($m['min_redeem_points'] ?? 1));
        if ($value < 1) {
            throw new ApiException('Points cannot be spent yet: no point value is set in the Back Office.', 'LOYALTY_NO_VALUE', 422);
        }
        $worthAll = $pts * $value;
        $target = min($worthAll, $balance);
        $use = min($pts, max($min, (int) ceil($target / $value)));
        if ($pts < $min) {
            throw new ApiException('The smallest redemption is '.$min.' points; this member has '.$pts.'.', 'LOYALTY_TOO_FEW', 422);
        }
        $cents = min($balance, $use * $value);

        return ['kind' => 'points', 'cents' => $cents, 'points' => $use, 'label' => 'Points '.$ref, 'meta' => ['redeem' => 'points', 'ref' => $ref, 'points' => $use, 'point_value_cents' => $value],
            'note' => $pts.' points ('.$this->money($worthAll).'). Using '.$use.' points pays '.$this->money($cents).($cents < $balance ? '; '.$this->money($balance - $cents).' left to pay.' : '.')];
    }

    /** Spends what quote() found. Safe to repeat with the same key. @param array<string, mixed> $q */
    public function spend(array $q, string $ref, string $orderRef, string $key): void
    {
        $ref = trim($ref);
        match ($q['kind']) {
            'voucher' => $this->bo->redeem($q['meta']['code'], $q['cents'], mb_substr($orderRef.'-'.substr(md5($key), 0, 8), 0, 60)),
            'points' => $this->bo->redeemPoints($ref, (int) $q['points'], mb_substr($orderRef, 0, 40), 'pos-'.substr(md5($key), 0, 24)),
            default => null,
        };
    }

    /** Gives the value back when the payment could not be recorded after it was spent. */
    public function unspend(array $q, string $key): void
    {
        if ($q['kind'] === 'points') {
            try {
                $this->bo->reversePoints('pos-'.substr(md5($key), 0, 24), 'The till could not record the payment');
            } catch (\Throwable) {
            }
        }
    }

    /** What the pay screen's "Check value" shows, without spending anything. */
    public function check(string $kind, string $ref, int $balanceCents): string
    {
        return $this->quote($kind, $ref, $balanceCents)['note'];
    }

    public static function cents(string|float $amount): int
    {
        return TotalsService::cents($amount);
    }
}
