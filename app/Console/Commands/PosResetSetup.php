<?php

namespace App\Console\Commands;

use App\Services\Sync\Journal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Puts this till back to "never set up", for testing a fresh setup against the Back Office. Takes a backup first, refuses while sales have not reached the
 * Back Office (unless told to discard them), and leaves only the permission list and plugin entries: no user, floor, menu or device. The next start shows setup.
 */
class PosResetSetup extends Command
{
    protected $signature = 'pos:reset-setup {--yes : do not ask} {--discard-unsynced : erase even if sales have not been sent to the Back Office}';

    protected $description = 'Erase this till completely and return it to first-run setup (test and re-install use)';

    public function handle(): int
    {
        $unsent = Schema::hasTable('sync_outbox') ? DB::table('sync_outbox')->whereNull('sent_at')->count() : 0;
        if ($unsent > 0 && ! $this->option('discard-unsynced')) {
            $this->error("{$unsent} event(s) have not reached the Back Office yet. Run `php artisan sync:run` first, or add --discard-unsynced to erase them.");

            return self::FAILURE;
        }
        if (! $this->option('yes') && ! $this->confirm('This erases EVERY order, user, menu item and setting on this till. Continue?', false)) {
            return self::FAILURE;
        }
        $this->info('Taking a backup first…');
        if (Artisan::call('pos:backup') !== 0) {
            $this->warn(trim(Artisan::output()));
            if (! $this->option('yes') && ! $this->confirm('The backup did not finish. Erase anyway?', false)) {
                return self::FAILURE;
            }
        }
        Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);   // DatabaseSeeder seeds the permission list and plugins only
        $this->line(trim(Artisan::output()));
        Journal::enabled() && $this->warn('Sync settings are still in .env: clear POS_SYNC_URL and POS_SYNC_TOKEN there if you set them by hand.');
        $this->info('Done. Open the till: it will show Server connection setup.');

        return self::SUCCESS;
    }
}
