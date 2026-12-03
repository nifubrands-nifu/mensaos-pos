<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class EnsureAdmin extends Command
{
    protected $signature = 'pos:ensure-admin';

    protected $description = 'The System Admin is created in the Back Office and synced here; this command no longer makes a local one';

    public function handle(): int
    {
        $this->info('Nothing to do: the System Admin comes from the Back Office with the first staff download (connect this till in Setup, or run php artisan sync:run).');

        return self::SUCCESS;
    }
}
