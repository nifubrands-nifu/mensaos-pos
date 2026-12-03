<?php

namespace App\Services\Demo;

use App\Models\Catalog\Item;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Staff;
use App\Services\Delivery\DeliveryService;
use App\Services\Orders\OrderService;
use App\Services\Payments\PaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demo data for the newer POS modules, loaded after DemoHistory: guests with data consent and a high-risk delivery customer, delivery
 * orders taken through the real delivery service (closed, cancelled and a failed one), storage-control batches and events, staff
 * schedules with accepted attendance, and external numbers on closed orders. Every step is independent and defensive: one the rules
 * refuse is counted as skipped, never forced, and a table a site has not migrated yet is left alone.
 */
final class DemoExtras
{
    /** @var array<string, int> */
    public array $done = ['guests' => 0, 'delivery' => 0, 'delivery_cancelled' => 0, 'shelf_batches' => 0, 'shelf_events' => 0, 'schedules' => 0, 'attendance' => 0, 'external' => 0, 'skipped' => 0];

    public function run(int $seed = 23): array
    {
        mt_srand($seed);
        $mgr = Staff::where('role', 'manager')->orderBy('id')->first() ?? throw new \RuntimeException('No manager yet. Run the seeders first.');
        $real = Carbon::now();
        try {
            $this->guests();
            $this->delivery($mgr, $real);
            $this->shelf($mgr, $real);
            $this->attendance($mgr, $real);
            $this->external($real);
        } finally {
            Carbon::setTestNow();
        }

        return $this->done;
    }

    private function guests(): void
    {
        if (! Schema::hasColumn('customers', 'data_consent')) {
            return;
        }
        $rows = [['Achieng Odhiambo', '0711000101', true, true, null], ['Brian Kiptoo', '0722000102', true, false, null], ['Cynthia Wairimu', '0733000103', false, false, null], ['David Mutua', '0744000104', true, true, null],
            ['Esther Njeri', '0755000105', true, true, null], ['Farouk Hassan', '0766000106', false, false, 'Refused delivery twice, did not pay']];
        foreach ($rows as [$name, $phone, $consent, $notify, $risk]) {
            $norm = DeliveryService::normalisePhone($phone) ?? $phone;
            if (Customer::where('phone_normalised', $norm)->exists()) {
                continue;
            }
            Customer::create(['name' => $name, 'phone' => $phone, 'phone_normalised' => $norm, 'is_active' => true, 'data_consent' => $consent, 'data_consent_at' => $consent ? now()->subDays(mt_rand(3, 40)) : null,
                'notify_order_status' => $notify, 'delivery_high_risk' => $risk !== null, 'delivery_risk_note' => $risk]);
            $this->done['guests']++;
        }
    }

    /** Delivery orders from past days, taken and driven through the real lifecycle. */
    private function delivery(Staff $mgr, Carbon $real): void
    {
        if (! Schema::hasColumn('orders', 'fulfilment')) {
            return;
        }
        $svc = app(DeliveryService::class);
        $orders = app(OrderService::class);
        $pay = app(PaymentService::class);
        $items = Item::query()->limit(40)->pluck('id')->all();
        $custs = Customer::where('is_active', true)->where('delivery_high_risk', false)->whereNotNull('phone_normalised')->limit(5)->get();
        $districts = ['Westlands', 'Kilimani', 'Lavington', 'Parklands', 'Karen', 'South C'];
        if (! $items || $custs->isEmpty()) {
            return;
        }
        try {
            for ($n = 0; $n < 8; $n++) {
                $t = $real->copy()->startOfDay()->subDays(1 + $n)->setTime(mt_rand(12, 20), mt_rand(0, 59));
                Carbon::setTestNow($t);
                try {
                    $c = $custs[$n % $custs->count()];
                    $r = $svc->create($mgr, ['mode' => $n % 4 === 3 ? 'pickup' : 'delivery', 'customer_id' => $c->id, 'address' => ['street' => (10 + $n).' Demo Road', 'district' => $districts[$n % count($districts)], 'landmark' => 'Next to the petrol station'], 'promise_minutes' => 45]);
                    $o = $r['order'];
                    for ($l = 0, $k = mt_rand(1, 3); $l < $k; $l++) {
                        try {
                            $orders->mutate($o->id, null, $mgr, fn (Order $x) => $orders->addItem($x, $mgr, ['item_id' => $items[mt_rand(0, count($items) - 1)], 'qty' => mt_rand(1, 2)]));
                        } catch (\Throwable) {
                        }
                    }
                    $orders->mutate($o->id, null, $mgr, fn (Order $x) => $orders->fire($x->load(['table:id,label', 'waiter:id,name']), $mgr));
                    if ($n === 6) {
                        Carbon::setTestNow($t->copy()->addMinutes(20));
                        $svc->cancel($mgr, $o->id, 'NOANSWER', 'Customer did not answer after three calls', null);
                        $this->done['delivery_cancelled']++;

                        continue;
                    }
                    Carbon::setTestNow($t->copy()->addMinutes(25));
                    try {
                        $pay->start($o->refresh(), $mgr, 'cash', null, ['reference' => 'DEMO'], 'demo-del-'.$o->id);
                    } catch (\Throwable) {
                    }
                    Carbon::setTestNow($t->copy()->addMinutes(35));
                    try {
                        $svc->pack($mgr, $o->id, 1, null);
                        $svc->dispatch($mgr, $o->id, null);
                        Carbon::setTestNow($t->copy()->addMinutes(55));
                        $svc->delivered($mgr, $o->id, null, null, 'signature');
                        Carbon::setTestNow($t->copy()->addMinutes(80));
                        $svc->driverReturn($mgr, $o->id, null, null);
                        $svc->close($mgr, $o->id, 'signature', null);
                    } catch (\Throwable) {
                        // pickup orders, or a rule that wants a driver on shift: left at the furthest step the rules allowed
                        $this->done['skipped']++;
                    }
                    $this->done['delivery']++;
                } catch (\Throwable) {
                    $this->done['skipped']++;
                }
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    /** Storage control: batches cooked through the past days, sold down, with a few expiries and write-offs. */
    private function shelf(Staff $mgr, Carbon $real): void
    {
        if (! Schema::hasTable('shelf_batches')) {
            return;
        }
        $items = Item::query()->orderBy('id')->limit(4)->pluck('id')->all();
        if (! $items || DB::table('shelf_batches')->exists()) {
            return;
        }
        foreach ($items as $i => $itemId) {
            $life = [180, 240, 120, 480][$i % 4];
            for ($d = 6; $d >= 0; $d--) {
                $cooked = $real->copy()->startOfDay()->subDays($d)->setTime(10 + $i, mt_rand(0, 30));
                if ($cooked->gt($real)) {
                    continue;
                }
                $qty = mt_rand(10, 30);
                $sold = mt_rand((int) ($qty * 0.5), $qty);
                $left = $qty - $sold;
                $bid = DB::table('shelf_batches')->insertGetId(['item_id' => $itemId, 'qty' => $qty, 'remaining' => $d === 0 ? $left : 0, 'cooked_at' => $cooked, 'expires_at' => $cooked->copy()->addMinutes($life), 'cook_staff_id' => $mgr->id,
                    'created_at' => $cooked, 'updated_at' => $cooked]);
                $ev = fn (string $type, float $q, Carbon $at, array $x = []) => DB::table('shelf_events')->insert(['item_id' => $itemId, 'batch_id' => $bid, 'type' => $type, 'qty' => $q, 'staff_id' => $mgr->id, 'risky' => false, 'created_at' => $at] + $x);
                $ev('cook', $qty, $cooked);
                $ev('sold', $sold, $cooked->copy()->addMinutes((int) ($life * 0.6)));
                $this->done['shelf_events'] += 2;
                if ($left > 0 && $d > 0) {
                    $ev('writeoff', $left, $cooked->copy()->addMinutes($life + 5), ['reason' => 'Expired']);
                    $this->done['shelf_events']++;
                }
                $this->done['shelf_batches']++;
            }
        }
    }

    /** Next to this week's schedules: sessions that were accepted by schedule, by time, and a couple a manager added by hand. */
    private function attendance(Staff $mgr, Carbon $real): void
    {
        if (! Schema::hasTable('attendance_schedules') || ! Schema::hasColumn('attendance_sessions', 'accept_rule') || DB::table('attendance_schedules')->exists()) {
            return;
        }
        $crew = Staff::where('is_active', true)->where('id', '!=', $mgr->id)->orderBy('id')->limit(5)->get();
        foreach ($crew as $si => $s) {
            for ($d = 8; $d >= 1; $d--) {
                $day = $real->copy()->startOfDay()->subDays($d);
                if (($d + $si) % 7 === 0) {
                    continue;   // a day off
                }
                $from = $day->copy()->setTime(9, 0);
                $to = $day->copy()->setTime(17, 0);
                DB::table('attendance_schedules')->insert(['staff_id' => $s->id, 'work_date' => $day->toDateString(), 'starts_at' => $from, 'ends_at' => $to, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
                $this->done['schedules']++;
                if (($d * 3 + $si) % 11 === 0) {
                    continue;   // scheduled but never came: shows as a no-show
                }
                $in = $from->copy()->addMinutes(mt_rand(-12, 25));
                $out = $to->copy()->addMinutes(mt_rand(-20, 60));
                $manual = ($d + $si) % 9 === 0;
                $rule = $manual ? 'none' : (mt_rand(0, 2) ? 'schedule' : 'time');
                $ain = $rule === 'schedule' ? $from : $in;
                $aout = $rule === 'schedule' ? $to : $out;
                DB::table('attendance_sessions')->insert(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'staff_id' => $s->id, 'clock_in_at' => $in, 'clock_out_at' => $out, 'clock_in_source' => $manual ? 'MANAGER' : 'PIN', 'clock_out_source' => $manual ? 'MANAGER' : 'PIN',
                    'accepted_in_at' => $manual ? null : $ain, 'accepted_out_at' => $manual ? null : $aout, 'accept_rule' => $manual ? null : $rule, 'accepted_minutes' => $manual ? null : $ain->diffInMinutes($aout),
                    'accepted_by_staff_id' => $manual ? null : $mgr->id, 'accepted_at' => $manual ? null : $out->copy()->addMinutes(30), 'is_manual' => $manual, 'note' => $manual ? 'Forgot to clock in, added by the manager' : null, 'created_at' => $in]);
                $this->done['attendance']++;
            }
        }
    }

    /** Orders that came through an aggregator or a phone line carry the other party's number. */
    private function external(Carbon $real): void
    {
        if (! Schema::hasColumn('orders', 'external_number')) {
            return;
        }
        $ids = Order::where('status', 'closed')->whereNull('external_number')->orderByDesc('id')->limit(12)->pluck('id');
        foreach ($ids as $i => $id) {
            DB::table('orders')->where('id', $id)->update(['external_number' => ['GLOVO-', 'JUMIA-', 'UBER-'][$i % 3].mt_rand(100000, 999999)]);
            $this->done['external']++;
        }
    }
}
