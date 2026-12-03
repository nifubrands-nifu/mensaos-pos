<?php

namespace App\Console\Commands;

use App\Services\Sync\SyncService;
use Illuminate\Console\Command;

class SyncStatus extends Command
{
    protected $signature = 'sync:status';

    protected $description = 'Show the Back Office sync state: version in use, last contact, queued events, warnings';

    public function handle(SyncService $sync): int
    {
        $s = $sync->status();
        foreach (['configured', 'terminal', 'applied_version', 'last_pull_at', 'last_push_at', 'queued', 'rejected', 'oldest_queued_at', 'last_error'] as $k) {
            $this->line(str_pad($k, 18).' '.var_export($s[$k], true));
        }
        foreach ($s['warnings'] ?? [] as $w) {
            $this->warn($w);
        }

        return self::SUCCESS;
    }
}
