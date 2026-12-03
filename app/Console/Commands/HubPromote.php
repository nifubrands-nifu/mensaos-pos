<?php

namespace App\Console\Commands;

use App\Services\Hub\Replica;
use Illuminate\Console\Command;

/** Used by the desktop app when a backup till takes over: it raises the epoch so the Back Office shuts the old main till out. */
class HubPromote extends Command
{
    protected $signature = 'hub:promote';

    protected $description = 'Make this till (restored from a backup till copy) the main till: raises the epoch';

    public function handle(): int
    {
        $this->info('Epoch is now '.Replica::promote().'. The Back Office will refuse the old main till from its next contact.');

        return 0;
    }
}
