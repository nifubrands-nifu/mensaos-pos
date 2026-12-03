<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

class IdempotencyPrune extends Command
{
    protected $signature = 'idempotency:prune';

    protected $description = 'Delete stored idempotency keys older than the configured retention.';

    public function handle(): int
    {
        $n = IdempotencyKey::where('created_at', '<', now()->subHours((int) config('pos.idempotency_ttl_hours', 24)))->delete();
        $this->info("Pruned $n idempotency keys.");

        return self::SUCCESS;
    }
}
