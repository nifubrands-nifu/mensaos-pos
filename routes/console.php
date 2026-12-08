<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Illuminate\Support\Facades\Schedule::command('idempotency:prune')->daily();
Illuminate\Support\Facades\Schedule::command('payments:reconcile')->everyMinute();
Illuminate\Support\Facades\Schedule::command('print:work')->everyMinute()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('menu:push')->everyTwoSeconds()->withoutOverlapping()->runInBackground()->when(fn () => (bool) config('pos.sync.auto', true) && (bool) config('pos.sync.menu_push', true));
// Changes made in the Back Office reach the till within seconds (the Back Office makes them live by itself); the full sync, with the journal push, stays every 30 seconds.
Illuminate\Support\Facades\Schedule::command('sync:pulse')->everyTwoSeconds()->withoutOverlapping()->runInBackground()->when(fn () => (bool) config('pos.sync.auto', true));
// The scheduler proves it is alive here; the page ticks (SyncTickController) take over the fast checks when this stops.
Illuminate\Support\Facades\Schedule::call(fn () => \App\Services\Sync\SyncState::put('scheduler_at', now()->toIso8601String()))->everyMinute()->name('scheduler-alive');
Illuminate\Support\Facades\Schedule::command('sync:run')->everyThirtySeconds()->withoutOverlapping()->when(fn () => (bool) config('pos.sync.auto', true));

Artisan::command('kitchen:autoserve', function (\App\Services\Kitchen\KitchenService $k) {
    $this->line('Served '.$k->autoServe().' ready line(s).');
})->purpose('Serve ready kitchen lines whose auto-serve delay is up (when the Back Office chose auto-serve)');
Illuminate\Support\Facades\Schedule::command('kitchen:autoserve')->everyMinute()->withoutOverlapping();

Illuminate\Support\Facades\Artisan::command('demo:history {--days=14 : how many days back} {--force : run even when real sales exist} {--no-extras : skip the delivery, storage, attendance and guest demo data}', function (App\Services\Demo\DemoHistory $d) {
    if (App\Models\Order::where('status', 'closed')->exists() && ! $this->option('force')) {
        $this->error('This till already has closed sales. Add --force to add demo history anyway.');

        return 1;
    }
    $days = max(1, min(60, (int) $this->option('days')));
    try {
        $r = $d->run($days);
    } catch (\Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info("Demo history: {$r['orders']} paid orders, {$r['voids']} voids, {$r['discounts']} discounts, {$r['tips']} tips, {$r['writeoffs']} write-offs, {$r['prepared']} chef-prepared items, {$r['fiscal']} fiscal receipts, {$r['shifts']} closed shifts ({$r['skipped']} skipped).");
    $this->line('Open Reports on the terminal, pick a date range, and the charts will have data.');
    if (! $this->option('no-extras')) {
        $this->call('demo:extras');
    }
})->purpose('Load back-dated demo sales so the POS reports have something to show');

Illuminate\Support\Facades\Artisan::command('demo:extras', function (App\Services\Demo\DemoExtras $d) {
    try {
        $r = $d->run();
    } catch (\Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info("Demo extras: {$r['guests']} guests, {$r['delivery']} delivery/pickup orders ({$r['delivery_cancelled']} cancelled), {$r['shelf_batches']} storage batches with {$r['shelf_events']} events, {$r['schedules']} schedules, {$r['attendance']} attendance sessions, {$r['external']} external order numbers ({$r['skipped']} skipped).");
})->purpose('Load demo data for delivery, storage control, attendance control, guests and closed orders (run after demo:history)');

Illuminate\Support\Facades\Schedule::command('pos:backup')->dailyAt('03:30')->withoutOverlapping();

Artisan::command('kds:tick', function () {
    app(\App\Services\Kds\Load::class)->tick();
    $n = app(\App\Services\Kds\Batches::class)->sweep();
    $n && $this->info("$n batch(es) expired.");
})->purpose('Kitchen load level (with its hold rule), and batch shelf life: mark expiring, write off expired');
Illuminate\Support\Facades\Schedule::command('kds:tick')->everyMinute()->withoutOverlapping();

Artisan::command('delivery:release', function (\App\Services\Delivery\DeliveryService $d) {
    $this->line('Released '.$d->releaseDue().' scheduled delivery order(s) to the kitchen.');
})->purpose('Send scheduled delivery orders to the kitchen when their preparation time has come (automatic mode)');
Illuminate\Support\Facades\Schedule::command('delivery:release')->everyMinute()->withoutOverlapping();

Illuminate\Support\Facades\Artisan::command('demo:coverage {--empty : only list tables with no rows}', function () {
    $rows = [];
    foreach (Illuminate\Support\Facades\Schema::getTableListing() as $t) {
        $t = preg_replace('/^.*\./', '', $t);
        if (in_array($t, ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'], true)) {
            continue;
        }
        $n = Illuminate\Support\Facades\DB::table($t)->count();
        if (! $this->option('empty') || $n === 0) {
            $rows[] = [$t, $n];
        }
    }
    $this->table(['Table', 'Rows'], $rows);
})->purpose('List every table with its row count, to see what the demo data still leaves empty');
