<?php

namespace App\Console\Commands;

use App\Services\Hub\Pairing;
use Illuminate\Console\Command;

/** Used by the desktop app to show a pairing QR on the main till. The console on this machine is trusted. */
class HubPair extends Command
{
    protected $signature = 'hub:pair {kind=waiter : terminal, waiter, stock, owner or backup} {--json}';

    protected $description = 'Make a one-time pairing code for a phone or another till (valid 10 minutes)';

    public function handle(): int
    {
        try {
            $code = Pairing::newCode((string) $this->argument('kind'), null);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->option('json') ? $this->line(json_encode(['code' => $code, 'kind' => $this->argument('kind'), 'expires_in' => 600])) : $this->info($code);

        return 0;
    }
}
