<?php

namespace App\Console\Commands;

use App\Services\Sync\SyncService;
use Illuminate\Console\Command;

class SyncPulse extends Command
{
    protected $signature = 'sync:pulse';

    protected $description = 'Tell the Back Office this till is online and download at once if anything changed there';

    public function handle(SyncService $sync): int
    {
        $r = $sync->pulse();
        $r['pulled'] && $this->line('Downloaded: '.$r['reason']);

        return self::SUCCESS;
    }
}
