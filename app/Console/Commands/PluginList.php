<?php

namespace App\Console\Commands;

use App\Plugins\PluginManager;
use Illuminate\Console\Command;

class PluginList extends Command
{
    protected $signature = 'plugin:list {--sync : register plugin folders that are not registered yet}';

    protected $description = 'List plugins on disk and their state.';

    public function handle(PluginManager $plugins): int
    {
        $this->option('sync') && $plugins->sync();
        $rows = array_map(fn ($p) => [$p['id'], $p['name'], $p['version'], $p['type'], ($p['installed'] ?? true) ? ($p['enabled'] ? 'enabled' : 'disabled') : 'not installed', $p['health'] ?? '-'], $plugins->listing());
        $this->table(['id', 'name', 'version', 'type', 'state', 'health'], $rows);
        foreach ($plugins->problems() as $dir => $why) {
            $this->warn("plugins/$dir: $why");
        }

        return self::SUCCESS;
    }
}
