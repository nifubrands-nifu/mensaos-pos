<?php

namespace App\Console\Commands;

use App\Exceptions\ApiException;
use App\Plugins\PluginManager;
use Illuminate\Console\Command;

class PluginInstall extends Command
{
    protected $signature = 'plugin:install {source : a plugin folder or a .zip file} {--force : replace the code of a plugin that is already installed (its settings are kept)}';

    protected $description = 'Install a plugin from a folder or zip. It starts disabled; configure and enable it on the Plugins screen.';

    public function handle(PluginManager $plugins): int
    {
        try {
            $row = $plugins->install((string) $this->argument('source'), (bool) $this->option('force'));
        } catch (ApiException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Installed {$row->name} {$row->version} ({$row->id}). It is disabled until you configure and enable it.");

        return self::SUCCESS;
    }
}
