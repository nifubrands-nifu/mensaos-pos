<?php

namespace App\Console\Commands;

use App\Services\Sync\SyncService;
use Illuminate\Console\Command;

class MenuPush extends Command
{
    protected $signature = 'menu:push {--force : send the menu even if nothing changed}';

    protected $description = 'Send this POS menu to the Back Office when it has changed (scheduled every 2 seconds)';

    public function handle(SyncService $sync): int
    {
        $r = $sync->pushMenu((bool) $this->option('force'));
        if ($r['sent'] || ! $r['ok'] || $this->option('force')) {
            $this->line($r['message']);
        }

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
