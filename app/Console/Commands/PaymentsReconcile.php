<?php

namespace App\Console\Commands;

use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;

class PaymentsReconcile extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Ask each plugin about payments that have been pending for a while (covers a lost callback).';

    public function handle(PaymentService $payments): int
    {
        $r = $payments->reconcile();
        $this->info("Checked {$r['checked']} pending payment(s); {$r['settled']} finished.");

        return self::SUCCESS;
    }
}
