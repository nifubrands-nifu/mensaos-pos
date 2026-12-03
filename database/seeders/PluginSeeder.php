<?php

namespace Database\Seeders;

use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Registers every plugin folder under plugins/ (disabled, so nothing charges until a manager sets it up)
 * and switches Cash on the first time, since it needs no settings. Safe to run again: a manager who
 * disabled Cash is not overridden.
 */
class PluginSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('plugins')) {
            $this->command?->error('The plugins table is missing. Run `php artisan migrate` first.');

            return;
        }
        $manager = app(PluginManager::class);
        $firstRun = ! Plugin::find('cash');
        $manager->sync();
        if ($firstRun && ($cash = Plugin::find('cash'))) {
            $manager->setEnabled($cash, true);
        }
    }
}
