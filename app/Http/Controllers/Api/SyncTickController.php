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
            return response()->json(['ok' => true, 'configured' => Journal::enabled(), 'ran' => false] + (Journal::enabled() ? $this->light(false) : ['light' => 'grey', 'queued' => 0, 'scheduler' => true, 'since' => null]));
        }
        // Where the background scheduler is not running (or has stopped), this page tick does its job: the 2-second "did the Back Office change anything?" check.
        $schedAt = SyncState::get('scheduler_at');
        $schedulerAlive = $schedAt && now()->diffInSeconds(\Illuminate\Support\Carbon::parse($schedAt), true) < 150;
        if (! $schedulerAlive && ! SyncState::get('fenced')) {
            try {
                $pl = Cache::lock('sync-pulse', 20);
                if ($pl->get()) {
                    try {
                        config(['pos.sync.timeout' => 4]);
                        $sync->pulse();
                        $pulsed = true;
                    } finally {
                        $pl->release();
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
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

        return response()->json(['ok' => true, 'configured' => true, 'ran' => $ran, 'last_pull_at' => SyncState::get('last_pull_at'), 'last_error' => SyncState::get('last_error')] + $this->light($pulsed ?? false));
    }

    /**
     * What the connection light shows: green (everything sent and the Back Office answered lately), amber (sales still waiting to be sent), red (the Back Office
     * has not answered for a while; the till keeps selling and sends everything when it is back), grey (this till is not connected, which is normal when it runs alone).
     *
     * @return array{light: string, queued: int, scheduler: bool, since: ?string}
     */
    private function light(bool $pulsed): array
    {
        $queued = (int) \Illuminate\Support\Facades\DB::table('sync_outbox')->whereNull('sent_at')->where(fn ($q) => $q->whereNull('last_error')->orWhere('last_error', 'not like', 'Rejected:%'))->count();
        $okAt = collect([SyncState::get('last_pull_at'), SyncState::get('last_push_at'), SyncState::get('heartbeat_at')])->filter()->map(fn ($v) => \Illuminate\Support\Carbon::parse($v))->max();
        $age = $okAt ? now()->diffInSeconds($okAt, true) : null;
        $err = SyncState::get('last_error');
        $light = ! Journal::enabled() ? 'grey' : (($err && ($age === null || $age > 120)) ? 'red' : ($queued > 0 ? 'amber' : 'green'));
        $schedAt = SyncState::get('scheduler_at');

        return ['light' => $light, 'queued' => $queued, 'scheduler' => (bool) ($schedAt && now()->diffInSeconds(\Illuminate\Support\Carbon::parse($schedAt), true) < 150), 'since' => $okAt?->toIso8601String()];
    }
}
