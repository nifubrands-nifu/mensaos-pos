<?php

namespace App\Services\Demo;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Staff;
use App\Services\Orders\OrderService;
use App\Services\Payments\PaymentService;
use App\Services\Payments\TipService;
use App\Services\Sync\SyncConfig;
use App\Services\Till\TillService;
use Illuminate\Support\Carbon;

/**
 * Back-dated trading history for viewing the reports: every sale goes through the real order, payment, tip and till
 * services, with the clock set to the time it "happened". A sale that a service refuses (an item that needs a choice,
 * a rule that blocks it) is skipped and counted, never forced.
 */
final class DemoHistory
{
    /** @var array<string, int> */
    public array $done = ['orders' => 0, 'voids' => 0, 'tips' => 0, 'skipped' => 0, 'shifts' => 0, 'discounts' => 0, 'writeoffs' => 0, 'prepared' => 0, 'fiscal' => 0, 'error' => null];

    public function __construct(private readonly OrderService $orders, private readonly PaymentService $pay, private readonly TillService $till, private readonly TipService $tips) {}

    public function run(int $days, int $seed = 11): array
    {
        mt_srand($seed);
        $cashier = Staff::where('role', 'manager')->orderBy('id')->first() ?? throw new \RuntimeException('No manager to run the till. Run the seeders first.');
        $waiters = Staff::where('is_active', true)->orderBy('id')->get();
        $items = Item::query()->limit(60)->pluck('id')->all();
        if (! $items || $waiters->isEmpty()) {
            throw new \RuntimeException('No menu items or staff yet. Run the seeders first.');
        }
        $tenders = array_merge(['cash', 'cash', 'cash'], array_map(fn ($m) => 'manual:'.$m['code'], array_values(array_filter(SyncConfig::manualTenders(), fn ($m) => empty($m['requires_reference'])))));
        $real = Carbon::now();
        try {
            for ($d = $days - 1; $d >= 0; $d--) {
                $day = $real->copy()->startOfDay()->subDays($d);
                $open = $day->copy()->setTime(8, 0);
                if ($open->gt($real)) {
                    continue;
                }
                Carbon::setTestNow($open);
                if ($this->till->current($cashier->id)) {
                    continue;   // a real shift is open: leave today alone
                }
                $this->till->open($cashier, '5000', 'Demo float', null);
                $count = (int) round((14 + ($day->dayOfWeekIso >= 5 ? 12 : 0)) * (0.8 + mt_rand(0, 40) / 100));
                $times = [];
                for ($i = 0; $i < $count; $i++) {
                    $times[] = $day->copy()->setTime([9, 11, 12, 12, 13, 13, 14, 17, 18, 19, 19, 20, 20, 21][mt_rand(0, 13)], mt_rand(0, 59));
                }
                sort($times);
                foreach ($times as $t) {
                    if ($t->gt($real->copy()->subMinutes(5))) {
                        continue;
                    }
                    Carbon::setTestNow($t);
                    $this->sale($cashier, $waiters[mt_rand(0, $waiters->count() - 1)], $items, $tenders[mt_rand(0, count($tenders) - 1)]);
                }
                $end = $day->copy()->setTime(23, 0);
                if ($end->gt($real)) {
                    continue;   // today: leave the shift open, like a real afternoon
                }
                Carbon::setTestNow($end);
                try {
                    if (mt_rand(1, 100) <= 60) {
                        $this->till->movement($cashier, 'withdrawal', (string) (mt_rand(2, 15) * 100), ['Supplier paid in cash', 'Ice and charcoal', 'Cleaning supplies'][mt_rand(0, 2)], null);
                    }
                } catch (\Throwable) {
                }
                // A sale that failed half way must not stop the shift closing: whatever is still open is voided like an abandoned tab.
                foreach (Order::whereIn('status', Order::LIVE)->get() as $left) {
                    try {
                        $this->orders->voidOrder($left->refresh(), $cashier, 'Abandoned', null);
                    } catch (\Throwable) {
                    }
                }
                $shift = $this->till->current($cashier->id);
                $expected = $shift ? $this->till->expectedCents($shift) : 0;
                $var = mt_rand(1, 100) <= 70 ? 0 : mt_rand(-80, 40) * 10;
                try {
                    // A count that differs from the till is asked for again; the same count entered again is final, so the shift always ends up closed.
                    $counted = number_format(max(0, $expected + $var) / 100, 2, '.', '');
                    for ($try = 0; $try < 5; $try++) {
                        $res = $this->till->close($cashier, $counted, $var ? 'Demo count difference' : null, null);
                        if (! empty($res['closed'])) {
                            break;
                        }
                    }
                    $this->done['shifts']++;
                } catch (\Throwable $e) {
                    $this->done['skipped']++;
                    $this->done['error'] = $e->getMessage();
                }
            }
        } finally {
            Carbon::setTestNow();
        }

        return $this->done;
    }

    private function sale(Staff $cashier, Staff $waiter, array $items, string $tender): void
    {
        try {
            $order = $this->orders->openNamed($waiter, 'tab', 'demo', null, mt_rand(1, 4));
            $added = 0;
            for ($l = 0, $n = mt_rand(1, 4); $l < $n; $l++) {
                try {
                    $this->orders->mutate($order->id, null, $waiter, fn (Order $o) => $this->orders->addItem($o, $waiter, ['item_id' => $items[mt_rand(0, count($items) - 1)], 'qty' => mt_rand(1, 2)]));
                    $added++;
                } catch (\Throwable) {
                }
            }
            if (! $added) {
                $this->done['skipped']++;

                return;
            }
            if (mt_rand(1, 100) <= 8) {
                $this->orders->mutate($order->id, null, $waiter, fn (Order $o) => $this->orders->fire($o->load(['table:id,label', 'waiter:id,name']), $waiter));
                $this->orders->voidOrder($order->refresh(), $cashier, 'Customer left', null);
                $this->done['voids']++;

                return;
            }
            if (mt_rand(1, 100) <= 10) {
                try {
                    $this->orders->mutate($order->id, null, $cashier, fn (Order $o) => $this->orders->setAdjustments($o, [5.0, 10.0, 15.0][mt_rand(0, 2)], 0.0, $cashier));
                    $this->done['discounts']++;
                } catch (\Throwable) {
                }
            }
            $this->orders->mutate($order->id, null, $waiter, fn (Order $o) => $this->orders->fire($o->load(['table:id,label', 'waiter:id,name']), $waiter));
            $this->kitchenAndWriteOff($order->refresh(), $cashier, $waiter);
            $r = $this->pay->start($order->refresh(), $cashier, $tender, null, ['reference' => 'DEMO'], 'demo-'.$order->id);
            $payment = $r['payment'];
            if ($payment->status === Payment::SUCCEEDED && mt_rand(1, 100) <= 35) {
                $bill = (int) round(((float) $payment->amount) * 100);
                $tip = number_format(max(1, intdiv($bill * mt_rand(5, 12), 100)) / 100, 2, '.', '');
                try {
                    $this->tips->record($cashier, $order->refresh(), $payment->id, mt_rand(1, 100) <= 90 ? 'tip' : 'charity', $tip);
                    $this->done['tips']++;
                } catch (\Throwable) {
                }
            }
            if (mt_rand(1, 100) <= 75) {
                try {
                    \App\Models\FiscalReceipt::create(['order_id' => $order->id, 'plugin_id' => 'etims', 'status' => mt_rand(1, 100) <= 92 ? 'submitted' : 'failed', 'attempts' => 1, 'reference' => 'DEMO-'.$order->id, 'submitted_at' => now(), 'last_error' => null, 'payload' => []]);
                    $this->done['fiscal']++;
                } catch (\Throwable) {
                }
            }
            $this->done['orders']++;
        } catch (\Throwable $e) {
            $this->done['skipped']++;
        }
    }

    /** Some sent items are cooked by a chef, and now and then one is thrown away with the cost put on the house or an employee. */
    private function kitchenAndWriteOff(Order $order, Staff $cashier, Staff $waiter): void
    {
        $t = Carbon::now();
        $lines = \App\Models\OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->orderBy('id')->get();
        if ($lines->count() > 1 && mt_rand(1, 100) <= 12) {
            try {
                $kind = ['house', 'employee', 'employee', 'waiter'][mt_rand(0, 3)];
                $emp = $kind === 'employee' ? Staff::where('is_active', true)->where('id', '!=', $waiter->id)->inRandomOrder()->value('id') : null;
                $this->orders->mutate($order->id, null, $cashier, fn (Order $o) => $this->orders->deleteItem($o, $cashier, $lines->first()->id, null, ['reason_code' => 'spoiled', 'write_off' => ['type' => $kind === 'employee' && ! $emp ? 'house' : $kind, 'staff_id' => $emp]]));
                $this->done['writeoffs']++;
                $lines = $lines->slice(1);
            } catch (\Throwable) {
            }
        }
        if (mt_rand(1, 100) <= 70) {
            $kitchen = app(\App\Services\Kitchen\KitchenService::class);
            foreach ($lines as $l) {
                try {
                    Carbon::setTestNow($t->copy()->addMinutes(2));
                    $kitchen->setStatus($cashier, $l->id, 'cooking', $cashier->id);
                    Carbon::setTestNow($t->copy()->addMinutes(mt_rand(6, 20)));
                    $kitchen->setStatus($cashier, $l->id, 'ready', $cashier->id);
                    $this->done['prepared']++;
                } catch (\Throwable) {
                }
            }
            Carbon::setTestNow($t->copy()->addMinutes(30));
        }
    }
}
