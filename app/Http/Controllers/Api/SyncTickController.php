<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Sync\Journal;
use App\Services\Sync\SyncService;
use App\Services\Sync\SyncState;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Keeps the till syncing without depending on the scheduler. Any open POS, KDS or clock page pings this every 30 seconds;
 * whoever gets there first runs one sync, everyone else is told when it last ran. When the scheduler IS running (the installed
 * app) this simply finds nothing due. A development setup with only `php artisan serve` therefore syncs too.
 */
class SyncTickController extends Controller
{
    private const EVERY_SECONDS = 25;

    public function __invoke(SyncService $sync): JsonResponse
    {
        if (! Journal::enabled() || ! config('pos.sync.auto', true)) {
            return response()->json(['ok' => true, 'configured' => Journal::enabled(), 'ran' => false]);
        }
        $last = SyncState::get('last_attempt_at');
        $due = ! $last || now()->diffInSeconds(\Illuminate\Support\Carbon::parse($last), true) >= self::EVERY_SECONDS;
        $ran = false;
        $lock = null;
        $got = false;
        if ($due) {
            try {
                $lock = Cache::lock('sync-tick', 60);
                $got = $lock->get();
            } catch (Throwable $e) {                       // a cache that cannot lock (not migrated, read-only) must not stop the till syncing
                report($e);
                $got = true;
            }
        }
        if ($due && $got) {
            try {
                config(['pos.sync.timeout' => 6]);
                $sync->run();
                $ran = true;
            } catch (Throwable $e) {
                report($e);
                SyncState::put('last_error', 'sync: '.mb_substr($e->getMessage(), 0, 200));
            } finally {
                try {
                    $lock?->release();
                } catch (Throwable) {
                }
            }
        }

        return response()->json(['ok' => true, 'configured' => true, 'ran' => $ran, 'last_pull_at' => SyncState::get('last_pull_at'), 'last_error' => SyncState::get('last_error')]);
    }
}
