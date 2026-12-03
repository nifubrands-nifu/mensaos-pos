<?php

namespace App\Console\Commands;

use App\Services\Hub\DbBackup;
use Illuminate\Console\Command;

class PosRestore extends Command
{
    protected $signature = 'pos:restore {file : a backup file, or just its name inside the backup folder} {--force : do not ask}';

    protected $description = 'Replace the till database with a backup (stop the till first; the current database is kept as pre-restore-*.sqlite)';

    public function handle(): int
    {
        $f = (string) $this->argument('file');
        if (! is_file($f)) {
            $f = DbBackup::dir().'/'.basename($f);
        }
        if (! $this->option('force') && ! $this->confirm('Replace the till database with '.basename($f).'? The till must be stopped.')) {
            return 1;
        }
        try {
            $before = DbBackup::restore($f);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->info('Restored. The previous database was kept as '.basename($before).'.');

        return 0;
    }
}
