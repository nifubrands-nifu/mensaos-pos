<?php

namespace App\Services\Reports;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Staff;
use App\Models\TillShift;
use App\Services\Orders\TotalsService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What a report is about: either one till shift or a trading period, and the sales, payments and refunds inside it, loaded once.
 *
 * - shift: the signed-in cashier's open shift (or a chosen shift when period selection is allowed). Payments and refunds are those stamped with the shift;
 *   the sales are the orders those payments settled, plus orders the cashier closed unpaid inside the shift's hours.
 * - period: trading days cut at the configured start of day, in the reports time zone. Payments by completion time, sales by closing time.
 * All amounts are integer cents here; the screens divide at the very end.
 */
class ReportContext
{
    public const SCOPES = ['shift' => 'My till shift', 'today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'Last 7 days', 'range' => 'Choose dates'];

    public CarbonInterface $start;

    public CarbonInterface $end;

    public ?TillShift $shift = null;

    public string $scope;

    public string $label;

    public string $tz;

    /** @var Collection<int, Payment> */
    public Collection $payments;

    /** @var Collection<int, Refund> */
    public Collection $refunds;

    /** @var Collection<int, array{order: Order, t: array<string, mixed>, total: int, tax: int, subtotal: int, discount: int, surcharge: int}> */
    public Collection $sales;

    /** @var Collection<int, Order> */
    public Collection $voided;

    /** @var Collection<int, Collection<int, Payment>> every succeeded payment of each sale (also those outside a shift scope), by order id */
    public Collection $orderPay;

    /** @var Collection<int, string> staff id => name */
    public Collection $names;

    private function __construct(public readonly Staff $by) {}

    public static function timezone(): string
    {
        return (string) (config('pos.reports.timezone') ?: config('app.timezone'));
    }

    public static function canSelectPeriod(): bool
    {
        return (bool) config('pos.reports.can_select_period', true);
    }

    /** @param array{scope?: ?string, from?: ?string, to?: ?string, shift_id?: mixed} $in */
    public static function make(Staff $by, array $in): self
    {
        $c = new self($by);
        $c->tz = self::timezone();
        $scope = (string) ($in['scope'] ?? 'shift');
        if (! isset(self::SCOPES[$scope])) {
            throw new ApiException('Choose a period from the list.', 'BAD_VALUE', 422);
        }
        if (! self::canSelectPeriod() && ($scope !== 'shift' || ! empty($in['shift_id']))) {
            throw new ApiException('This store only allows reports for the current till shift.', 'PERIOD_LOCKED', 403);
        }
        $c->scope = $scope;
        $scope === 'shift' ? $c->forShift($in['shift_id'] ?? null) : $c->forPeriod($scope, $in['from'] ?? null, $in['to'] ?? null);
        $c->load();

        return $c;
    }

    private function forShift(mixed $id): void
    {
        $q = TillShift::query();
        $shift = $id
            ? $q->find((int) $id)
            : TillShift::where('cashier_id', $this->by->id)->where('status', 'open')->orderByDesc('id')->first();
        if (! $shift) {
            throw new ApiException($id ? 'That till shift does not exist.' : 'You have no open till shift. Open one, or choose a day to report on.', 'NO_SHIFT', 409);
        }
        if ($id && (int) $shift->cashier_id !== $this->by->id && ! $this->by->isManager() && ! $this->by->hasPermission('REPORTS_VIEW')) {
            throw new ApiException('You can only open your own till shifts.', 'FORBIDDEN', 403);
        }
        $this->shift = $shift;
        $this->start = $shift->opened_at->copy()->setTimezone($this->tz);
        $this->end = ($shift->closed_at ?? now())->copy()->setTimezone($this->tz);
        $who = Staff::find($shift->cashier_id)?->name ?? 'cashier';
        $this->label = 'Till shift #'.$shift->id.' · '.$who.' · '.$this->start->format('D j M H:i').' – '.($shift->closed_at ? $this->end->format('H:i') : 'now');
    }

    private function forPeriod(string $scope, ?string $from, ?string $to): void
    {
        $startAt = (string) config('pos.reports.business_day_start', '00:00');
        $startAt = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startAt) ? $startAt : '00:00';
        $now = Carbon::now($this->tz);
        $today = $now->copy()->startOfDay();
        if ($now->format('H:i') < $startAt) {
            $today->subDay();                   // before the day has started we are still in yesterday's trading day
        }
        $day = fn (string $d) => Carbon::createFromFormat('!Y-m-d', $d, $this->tz);
        [$h, $m] = array_map('intval', explode(':', $startAt));
        $at = fn (CarbonInterface $d) => $d->copy()->setTime($h, $m);
        switch ($scope) {
            case 'today':
                $a = $today;
                $b = $today;
                break;
            case 'yesterday':
                $a = $today->copy()->subDay();
                $b = $a;
                break;
            case 'week':
                $a = $today->copy()->subDays(6);
                $b = $today;
                break;
            default:
                foreach (['from' => $from, 'to' => $to ?: $from] as $k => $v) {
                    if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
                        throw new ApiException('Choose the '.$k.' date.', 'BAD_VALUE', 422, ['field' => $k]);
                    }
                }
                $a = $day((string) $from);
                $b = $day((string) ($to ?: $from));
                if ($b->lt($a)) {
                    throw new ApiException('The end date is before the start date.', 'BAD_VALUE', 422, ['field' => 'to']);
                }
                if ($a->diffInDays($b) >= (int) config('pos.reports.max_days', 92)) {
                    throw new ApiException('Choose a period of '.(int) config('pos.reports.max_days', 92).' days or less.', 'BAD_VALUE', 422, ['field' => 'to']);
                }
        }
        $this->start = $at($a);
        $this->end = $at($b)->addDay();             // exclusive
        $last = $this->end->copy()->subDay();
        $this->label = $a->isSameDay($last) ? $a->format('l j M Y') : $a->format('j M').' – '.$last->format('j M Y');
    }

    private function load(): void
    {
        $utc = fn (CarbonInterface $t) => $t->copy()->setTimezone((string) config('app.timezone'));   // the database holds times in the app timezone
        if ($this->shift) {
            $sid = $this->shift->id;
            $this->payments = Payment::where('status', Payment::SUCCEEDED)->where('shift_id', $sid)->get();
            $this->refunds = Refund::where('status', 'succeeded')->where('shift_id', $sid)->get();
            $orderIds = $this->payments->pluck('order_id')->unique();
            $unpaid = Order::where('status', 'closed')->whereIn('closed_by_staff_id', array_filter([$this->shift->cashier_id, $this->shift->cashier_staff_id]))->whereBetween('closed_at', [$utc($this->start), $utc($this->end)])->pluck('id');
            $orders = Order::whereIn('id', $orderIds->merge($unpaid)->unique())->where('status', 'closed')->whereNull('merged_into_order_id');
            $voided = Order::where('status', 'voided')->whereIn('voided_by_staff_id', array_filter([$this->shift->cashier_id, $this->shift->cashier_staff_id]))->whereBetween('closed_at', [$utc($this->start), $utc($this->end)]);
        } else {
            $a = $utc($this->start);
            $b = $utc($this->end);
            $this->payments = Payment::where('status', Payment::SUCCEEDED)->where('completed_at', '>=', $a)->where('completed_at', '<', $b)->get();
            $this->refunds = Refund::where('status', 'succeeded')->where('created_at', '>=', $a)->where('created_at', '<', $b)->get();
            $orders = Order::where('status', 'closed')->whereNull('merged_into_order_id')->where('closed_at', '>=', $a)->where('closed_at', '<', $b);
            $voided = Order::where('status', 'voided')->where('closed_at', '>=', $a)->where('closed_at', '<', $b);
        }
        $totals = new TotalsService;
        $this->sales = $orders->with(['items', 'discounts', 'table'])->orderBy('closed_at')->orderBy('id')->get()->map(function (Order $o) use ($totals) {
            $t = $totals->forOrder($o);

            return ['order' => $o, 't' => $t, 'total' => TotalsService::cents($t['total']), 'tax' => TotalsService::cents($t['tax']), 'subtotal' => TotalsService::cents($t['subtotal']),
                'discount' => TotalsService::cents($t['discount']), 'surcharge' => TotalsService::cents($t['surcharge'])];
        })->values();
        $this->voided = $voided->with('table')->orderBy('closed_at')->get();
        $this->orderPay = $this->sales->isEmpty() ? collect() : Payment::where('status', Payment::SUCCEEDED)->whereIn('order_id', $this->sales->pluck('order.id'))->get()->groupBy('order_id');
        $ids = $this->sales->pluck('order.waiter_id')->merge($this->payments->pluck('staff_id'))->merge($this->refunds->pluck('staff_id'))->merge($this->voided->pluck('waiter_id'))->merge($this->voided->pluck('voided_by_staff_id'))
            ->merge($this->shift ? [$this->shift->cashier_id] : [])->filter()->unique();
        $this->names = Staff::whereIn('id', $ids)->pluck('name', 'id');
    }

    /** Minutes after midnight at which the trading day starts. */
    public function dayStartMinutes(): int
    {
        $v = (string) config('pos.reports.business_day_start', '00:00');

        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $v, $m) ? (int) $m[1] * 60 + (int) $m[2] : 0;
    }

    /** The trading day (Y-m-d) a moment belongs to. */
    public function dayKey(CarbonInterface $t): string
    {
        return $t->copy()->setTimezone($this->tz)->subMinutes($this->dayStartMinutes())->format('Y-m-d');
    }

    /** A moment shown in the reports time zone. */
    public function local(?CarbonInterface $t, string $fmt = 'H:i'): string
    {
        return $t ? $t->copy()->setTimezone($this->tz)->format($fmt) : '';
    }

    public function name(?int $id): string
    {
        if (! $id) {
            return '—';
        }
        if (! isset($this->names[$id])) {
            $this->names[$id] = Staff::find($id)?->name ?? '#'.$id;      // someone who only appears in a write-off or an audit row
        }

        return $this->names[$id];
    }

    /** Payments in the scope that took no money (a complimentary house account): "Without revenue". */
    public static function isWithoutRevenue(Payment $p): bool
    {
        return $p->method === 'house' && (($p->meta['kind'] ?? null) === 'complimentary' || str_starts_with((string) $p->tender_label, 'Complimentary'));
    }
}
