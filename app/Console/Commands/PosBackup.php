<?php

namespace App\Console\Commands;

use App\Services\Hub\DbBackup;
use Illuminate\Console\Command;

class PosBackup extends Command
{
    protected $signature = 'pos:backup {--keep= : how many dated backups to keep (default from POS_BACKUP_KEEP)} {--list : list the backups instead}';

    protected $description = 'Take a verified hot backup of the till database';

    public function handle(): int
    {
        if ($this->option('list')) {
            foreach (DbBackup::list() as $f) {
                $this->line(basename($f).'  '.number_format(filesize($f) / 1024).' KB');
            }

            return 0;
        }
        try {
            $r = DbBackup::run($this->option('keep') !== null ? (int) $this->option('keep') : null);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->info('Backup saved: '.$r['file'].' ('.number_format($r['bytes'] / 1024).' KB). Keeping '.$r['kept'].'.');

        return 0;
    }
}
