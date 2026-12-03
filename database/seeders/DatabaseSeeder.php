<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * The POS seeds only what the software itself needs: the permission catalogue and the plugin registry.
 * Layouts, tables, menu items, users, rights, price lists, production places… are created in the Back Office and arrive by sync
 * (a new till connects with its sync code and receives everything). For a demo world in tests, see DemoWorldSeeder.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('plugins')) {
            $this->command?->error('Tables are missing. Run `php artisan migrate` first.');

            return;
        }
        $this->call([PermissionSeeder::class, PluginSeeder::class]);
        $this->command?->info('Nothing else is seeded here: connect this till to the Back Office and its floor, menu and users sync down.');
    }
}
