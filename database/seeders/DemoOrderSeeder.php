<?php

namespace Database\Seeders;

use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\Staff;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A few open orders so Floor Plan / All Tables / By Waiter / Tabs have
 * something to show immediately: 5 table orders and 2 tabs.
 */
class DemoOrderSeeder extends Seeder
{
    public function run(): void
    {
        if (Order::query()->exists()) {
            return;
        }

        $staff = Staff::pluck('id', 'name');
        $tables = RestaurantTable::pluck('id', 'label');

        if ($staff->isEmpty() || $tables->isEmpty()) {
            return;
        }

        // Table orders: [table label, waiter, guests, minutes ago, items]
        $this->order('table', $tables['3'], null, $staff['Lily'], 2, 5, [
            ['Clam Chowder', 1, 1, 12.00], ['Lemon Cake', 2, 1, 6.00],
        ]);
        $this->order('table', $tables['9'], null, $staff['Lily'], 1, 28, [
            ['Margherita', 1, 1, 11.00],
        ]);
        $this->order('table', $tables['7'], null, $staff['Lily'], 2, 42, [
            ['BBQ Pizza', 1, 1, 13.00], ['Craft Ale', 2, 2, 4.00],
        ]);
        $this->order('table', $tables['22'], null, $staff['Eugene'], 3, 10, [
            ['Coleslaw', 1, 1, 2.00], ['Grilled Chops', 2, 1, 15.00],
        ]);
        $this->order('table', $tables['34'], null, $staff['James'], 2, 2, []); // just opened -> "idle"

        // Tabs (no table, named)
        $this->order('tab', null, 'kevin', $staff['James'], 1, 6, [
            ['Kidney Pie', 1, 1, 9.00], ['Ale', 1, 2, 4.00], ['Blackberry Wine', 1, 4, 5.75],
        ]);
        $this->order('tab', null, 'michael', $staff['James'], 2, 15, [
            ['4-Cheese Pizza', 1, 1, 13.00], ['Ale', 1, 1, 4.00], ['BBQ Pizza', 2, 2, 13.00],
        ]);
    }

    /** @param array<int, array{0: string, 1: int, 2: int, 3: float}> $items name, guest, qty, price */
    private function order(string $type, ?int $tableId, ?string $tabName, int $waiterId, int $guests, int $minutesAgo, array $items): void
    {
        $order = Order::create([
            'order_type' => $type,
            'table_id' => $tableId,
            'active_table_id' => $tableId,
            'tab_name' => $tabName,
            'waiter_id' => $waiterId,
            'guest_count' => $guests,
            'opened_at' => now()->subMinutes($minutesAgo),
        ]);

        for ($n = 1; $n <= $guests; $n++) {
            $order->guests()->create(['sequence_no' => $n]);
        }
        if ($tableId) {
            DB::table('order_tables')->insert(['order_id' => $order->id, 'table_id' => $tableId, 'is_primary' => true, 'active_key' => $tableId]);
        }

        // Demo lines are free-text (not linked to the catalog) and already sent to the kitchen.
        foreach ($items as [$name, $guest, $qty, $price]) {
            $order->items()->create([
                'name' => $name,
                'guest_number' => $guest,
                'qty' => $qty,
                'unit_price' => $price,
                'status' => 'queued',
                'sent_at' => $order->opened_at,
            ]);
        }
    }
}
