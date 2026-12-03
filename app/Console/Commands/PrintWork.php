<?php

namespace App\Console\Commands;

use App\Services\Devices\PrintService;
use App\Services\Fiscal\FiscalService;
use Illuminate\Console\Command;

class PrintWork extends Command
{
    protected $signature = 'print:work';

    protected $description = 'Retry print jobs that are waiting for a printer and fiscal receipts that are waiting to be reported.';

    public function handle(PrintService $print, FiscalService $fiscal): int
    {
        $p = $print->work();
        $f = $fiscal->work();
        $this->info("Print: tried {$p['tried']}, printed {$p['printed']}. Fiscal: tried {$f['tried']}, submitted {$f['submitted']}.");

        return self::SUCCESS;
    }
}
