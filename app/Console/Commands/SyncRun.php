<?php

namespace App\Console\Commands;

use App\Services\Sync\SyncService;
use Illuminate\Console\Command;

class SyncRun extends Command
{
    protected $signature = 'sync:run {--pull : only fetch configuration} {--push : only send the journal}';

    protected $description = 'Sync with the Back Office: pull published configuration, push the journal of sales, payments and shifts';

    public function handle(SyncService $sync): int
    {
        if (! \App\Services\Sync\Journal::enabled()) {
            $this->line('Sync is not configured (set POS_SYNC_URL and POS_SYNC_TOKEN). Running stand-alone.');

            return self::SUCCESS;
        }
        $both = ! $this->option('pull') && ! $this->option('push');
        $r = $sync->run($both || $this->option('pull'), $both || $this->option('push'));
        $this->line('Pull: '.$r['pull']['message']);
        $this->line('Push: '.$r['push']['message']);

        return $r['pull']['ok'] && $r['push']['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
