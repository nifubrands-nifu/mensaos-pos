<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * A complete demo world (staff, floor, menu, a few open orders…) for AUTOMATED TESTS and offline development only.
 * A real till is never seeded: the floor, tables, menu, users and rights all come from the Back Office through the sync.
 * Run it by hand with `php artisan db:seed --class=DemoWorldSeeder`.
 *
 * The demo PINs are for LOCAL DEVELOPMENT ONLY.
 */
class DemoWorldSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('attendance_sessions') || ! Schema::hasTable('items')) {
            $this->command?->error('Tables are missing. Run `php artisan migrate` first.');

            return;
        }

        $this->call([
            PermissionSeeder::class,
            StaffSeeder::class,
            AttendanceSeeder::class,
            StaffPermissionSeeder::class,
            FloorPlanSeeder::class,
            CatalogSeeder::class,
            DiscountSeeder::class,
            PluginSeeder::class,
        ]);
        if (config('pos.demo_orders', true)) {
            $this->call(KdsDemoSeeder::class);   // demo batches, temperatures and chef figures   // a few open orders and tabs (the test base turns this off); the 30 days of history is separate: db:seed --class=DemoHistorySeeder
            $this->call(DemoOrderSeeder::class);
        }
    }
}
