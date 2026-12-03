<?php

namespace Database\Seeders;

use App\Models\Order;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Historical trading for the POS reports: 30 days of CLOSED and fully PAID orders on closed till shifts.
 * There are no open orders, open shifts or tabs, so nothing here is "live" at the till.
 *
 *   php artisan db:seed --class=DemoHistorySeeder
 */
class DemoHistorySeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('till_shifts') || Order::where('close_reason', 'demo-history')->exists()) {
            return;
        }
        $staff = DB::table('staff')->where('is_active', true)->orderBy('id')->get(['id', 'name']);
        $items = DB::table('items')->where('is_active', true)->get(['id', 'name', 'course']);
        $tables = DB::table('restaurant_tables')->pluck('id')->all();
        if ($staff->isEmpty() || $items->isEmpty()) {
            $this->command?->warn('No staff or menu items yet; run the main seeders first.');

            return;
        }
        mt_srand(11);
        $price = fn ($name) => 300 + (crc32($name) % 120) * 10;            // a steady demo price per item, 3.00 to 14.90
        $tenders = [['cash', 'Cash', 'cash'], ['card', 'Card', 'card'], ['mobile', 'M-Pesa', 'mpesa'], ['mobile', 'M-Pesa', 'mpesa'], ['card', 'Card', 'card']];
        $has = fn ($t, $c) => Schema::hasColumn($t, $c);
        $n = 0;
        for ($d = 30; $d >= 1; $d--) {
            $day = now()->subDays($d)->startOfDay();
            foreach ([[8, 15], [15, 23]] as $si => [$from, $to]) {
                $cashier = $staff[($d + $si) % $staff->count()];
                $open = $day->copy()->setTime($from, 0);
                $close = $day->copy()->setTime($to, 5);
                $shift = DB::table('till_shifts')->insertGetId(['cashier_id' => $cashier->id, 'status' => 'closed', 'opening_float' => 5000, 'opened_at' => $open, 'closed_at' => $close, 'closed_by_id' => $cashier->id,
                    'created_at' => $open, 'updated_at' => $close]);
                $cash = 0;
                $count = mt_rand(10, 26) + ($day->isWeekend() ? 8 : 0);
                for ($k = 0; $k < $count; $k++) {
                    $at = $day->copy()->setTime(mt_rand($from, $to - 1), mt_rand(0, 59));
                    $done = $at->copy()->addMinutes(mt_rand(25, 70));
                    $type = ['table', 'table', 'table', 'take_out', 'quick_service'][mt_rand(0, 4)];
                    $waiter = $staff[mt_rand(0, $staff->count() - 1)]->id;
                    $oid = DB::table('orders')->insertGetId(array_filter([
                        'order_type' => $type, 'table_id' => $type === 'table' && $tables ? $tables[array_rand($tables)] : null, 'waiter_id' => $waiter, 'guest_count' => mt_rand(1, 5), 'status' => 'closed',
                        'opened_at' => $at, 'closed_at' => $done, 'closed_by_staff_id' => $cashier->id, 'close_reason' => 'demo-history',
                    ], fn ($v) => $v !== null));
                    $total = 0;
                    foreach ($items->random(min($items->count(), mt_rand(1, 4))) as $it) {
                        $q = mt_rand(1, 2);
                        $p = $price($it->name) / 100;
                        $row = ['order_id' => $oid, 'name' => $it->name, 'course' => $it->course, 'guest_number' => 1, 'qty' => $q, 'unit_price' => $p, 'status' => 'served', 'created_at' => $at];
                        $has('order_items', 'item_id') && $row['item_id'] = $it->id;
                        $has('order_items', 'created_by_staff_id') && $row['created_by_staff_id'] = $waiter;
                        DB::table('order_items')->insert($row);
                        $total += $q * $p;
                    }
                    [$method, $label, $plugin] = $tenders[mt_rand(0, 4)];
                    $pay = ['order_id' => $oid, 'plugin_id' => $plugin, 'method' => $method, 'tender_label' => $label, 'amount' => round($total, 2), 'currency' => 'KES', 'status' => 'succeeded',
                        'merchant_ref' => 'demo-'.$oid, 'staff_id' => $cashier->id, 'completed_at' => $done, 'created_at' => $done, 'updated_at' => $done];
                    $has('payments', 'shift_id') && $pay['shift_id'] = $shift;
                    DB::table('payments')->insert($pay);
                    $method === 'cash' && $cash += $total;
                    $n++;
                }
                $expected = 5000 + round($cash, 2);
                $var = mt_rand(1, 100) <= 75 ? 0 : mt_rand(-20, 10);
                DB::table('till_shifts')->where('id', $shift)->update(['expected_cash' => $expected, 'counted_cash' => $expected + $var, 'variance' => $var]);
            }
        }
        $this->command?->info("$n closed, paid orders over 30 days (history only; nothing is open).");
    }
}
