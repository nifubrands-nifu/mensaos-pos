<?php

namespace App\Services\Sync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Talks to the Back Office. The POS always initiates:
 *   pull   GET  config   -> verify checksum -> apply -> ack          (keeps working from the last good package when offline)
 *   push   POST events   -> mark what the back office took as sent   (retried until accepted; duplicates are harmless)
 *   beat   POST heartbeat (version, queue length)
 * Every step is safe to repeat. Failures are recorded (sync:status) and never touch till operations.
 */
class SyncService
{
    public function __construct(private readonly ConfigApplier $applier, private readonly StaffApplier $staffApplier = new StaffApplier) {}

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('pos.sync.url'), '/').'/api/v1/sync')->withToken((string) config('pos.sync.token'))
            ->withHeaders(['X-Primary-Epoch' => (string) \App\Services\Hub\Replica::epoch()])
            // The cloud says another till took over (a backup was promoted): stop talking to it and tell the till's owner (see Install::status).
            // (the middleware gets the raw PSR-7 response, not Laravel's wrapper: getStatusCode(), and the body stream must be rewound after reading)
            ->withResponseMiddleware(function (\Psr\Http\Message\ResponseInterface $res) {
                if ($res->getStatusCode() === 409) {
                    $body = (string) $res->getBody();
                    $res->getBody()->rewind();
                    if ((json_decode($body, true)['code'] ?? null) === 'STALE_PRIMARY') {
                        SyncState::put('fenced', true);
                    }
                }

                return $res;
            })
            ->acceptJson()->timeout((int) config('pos.sync.timeout', 10))->retry(2, 300, throw: false);
    }

    /** @return array{ok: bool, message: string, version: int|null} */
    public function pull(): array
    {
        $terminal = (string) config('pos.sync.terminal');
        $have = SyncConfig::version();
        try {
            $res = $this->http()->timeout(60)->get('config', ['have' => $have ?? 0, 'terminal' => $terminal]);
        } catch (ConnectionException $e) {
            return $this->fail('pull', 'The back office cannot be reached.');
        }
        if (! $res->ok() || ! $res->json('ok')) {
            return $this->fail('pull', $res->json('error') ?: 'The back office answered '.$res->status().'.');
        }
        SyncState::put('last_pull_at', now()->toIso8601String());
        if ($res->json('up_to_date')) {
            // A previous apply may not have been acknowledged yet.
            $this->ackPending();
            SyncState::put('last_error', null);
            // The Back Office answers "up to date" with no version when nothing has been published for this site yet: say so instead of looking connected-but-empty.
            $none = $res->json('version') === null && $have === null;
            SyncState::put('nothing_published', $none);
            if ($none) {
                return ['ok' => true, 'message' => 'Connected, but the Back Office has no settings to send yet. Add them in the Back Office (floor, menu, users): they arrive here by themselves within seconds.', 'version' => null];
            }

            return ['ok' => true, 'message' => 'Configuration is up to date.', 'version' => $have];
        }

        $pkg = $res->json();
        $entities = $pkg['entities'] ?? null;
        if (! is_array($entities) || ! isset($pkg['version'], $pkg['checksum'])) {
            return $this->fail('pull', 'The configuration answer was incomplete.');
        }
        if (Canonical::checksum($entities) !== $pkg['checksum']) {
            $this->ack((int) $pkg['version'], 'failed', 'Checksum mismatch: the package was damaged in transit.');

            return $this->fail('pull', 'The configuration failed its checksum, so it was not applied.');
        }
        if ($have !== null && (int) $pkg['version'] < $have) {
            // A rollback is a NEW, higher version, so a lower number never legitimately arrives.
            return $this->fail('pull', 'The back office sent an older version than the one in use. Ignored.');
        }
        try {
            $warnings = $this->applier->apply($pkg);
        } catch (Throwable $e) {
            $this->ack((int) $pkg['version'], 'failed', mb_substr($e->getMessage(), 0, 240));

            return $this->fail('pull', 'The configuration could not be applied: '.$e->getMessage());
        }
        SyncState::put('package', ['version' => (int) $pkg['version'], 'checksum' => $pkg['checksum'], 'entities' => $entities, 'published_at' => $pkg['published_at'] ?? null]);
        SyncState::put('applied_version', (int) $pkg['version']);
        SyncState::put('nothing_published', false);
        SyncState::put('warnings', $warnings);
        SyncState::put('last_error', null);
        SyncState::put('ack_pending', (int) $pkg['version']);
        SyncConfig::forget();
        SyncConfig::applyToRuntime();
        $this->ackPending();

        return ['ok' => true, 'message' => 'Applied configuration version '.$pkg['version'].'.', 'version' => (int) $pkg['version']];
    }

    /** Fetch who may sign in here and apply it. Unchanged lists cost one small call; a failure leaves the last list in force. @return array{ok: bool, message: string} */
    /**
     * Test prints asked for in the Back Office: print a test slip on the device (or check its connection) and report the result back.
     * Never fails the sync: an offline Back Office just means no commands.
     */
    public function runCommands(): int
    {
        $n = 0;
        try {
            $res = $this->http()->get('commands', ['terminal' => (string) config('pos.sync.terminal')]);
            if (! $res->ok() || ! $res->json('ok')) {
                return 0;
            }
            foreach ((array) $res->json('commands', []) as $c) {
                $dev = \App\Models\Device::where('external_code', (string) ($c['device'] ?? ''))->first();
                if (! $dev) {
                    $r = ['ok' => false, 'message' => 'This till does not have that device.'];
                } else {
                    try {
                        $svc = app(\App\Services\Devices\DeviceService::class);
                        $r = $dev->type === 'printer' ? $svc->identify($dev) : $svc->test($dev);
                    } catch (\Throwable $e) {
                        $r = ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 200)];
                    }
                }
                $this->http()->post('commands/'.(int) $c['id'].'/result', ['ok' => (bool) $r['ok'], 'message' => (string) $r['message']]);
                $n++;
            }
        } catch (\Throwable $e) {
            return $n;
        }

        return $n;
    }

    public function pullStaff(): array
    {
        try {
            $res = $this->http()->get('staff', ['have' => (string) SyncState::get('staff_checksum', ''), 'terminal' => (string) config('pos.sync.terminal')]);
        } catch (ConnectionException $e) {
            return $this->fail('staff', 'The back office cannot be reached.');
        }
        if (! $res->ok() || ! $res->json('ok')) {
            return $this->fail('staff', $res->json('error') ?: 'The back office answered '.$res->status().'.');
        }
        if ($res->json('up_to_date')) {
            DB::table('staff')->whereNotNull('external_code')->where('is_active', true)->update(['synced_at' => now()]);   // confirmed as still current

            return ['ok' => true, 'message' => 'Staff list is up to date.'];
        }
        $staff = $res->json('staff');
        if (! is_array($staff) || ! is_string($res->json('checksum')) || Canonical::checksum($staff) !== $res->json('checksum')) {
            return $this->fail('staff', 'The staff list failed its checksum, so it was not applied.');
        }
        $warnings = $this->staffApplier->apply($staff, (array) $res->json('permission_catalog', []));
        SyncState::put('staff_checksum', $res->json('checksum'));
        SyncState::put('staff_pulled_at', now()->toIso8601String());
        SyncState::put('staff_warnings', $warnings);

        return ['ok' => true, 'message' => 'Applied the staff list ('.count($staff).' people).'];
    }

    /**
     * Today's and tomorrow's reservations from the Back Office (online bookings included). Conditional on a checksum, so an unchanged
     * answer costs nothing. Offline, the host keeps working from the bookings already here.
     *
     * @return array{ok: bool, message: string}
     */
    public function pullBookings(): array
    {
        try {
            $res = $this->http()->get('bookings', ['have' => (string) SyncState::get('bookings_checksum', '')]);
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'Bookings: the back office cannot be reached.'];
        }
        if (! $res->ok() || ! $res->json('ok')) {
            return ['ok' => false, 'message' => 'Bookings: the back office answered '.$res->status().'.'];
        }
        if ($res->json('up_to_date')) {
            return ['ok' => true, 'message' => 'Bookings are up to date.'];
        }
        $r = app(\App\Services\Host\ReservationSync::class)->apply((array) $res->json('reservations', []));
        SyncState::put('bookings_checksum', (string) $res->json('checksum'));
        SyncState::put('last_bookings_at', now()->toIso8601String());

        return ['ok' => true, 'message' => "Bookings: {$r['created']} new, {$r['updated']} changed."];
    }

    /** @return array{ok: bool, sent: int, message: string} */
    /**
     * Sends this till's menu to the Back Office whenever it has changed (checked every 2 seconds by menu:push; the check is four cheap aggregate
     * queries, the menu itself is only built and sent when its fingerprint moved). The Back Office adds what it does not have yet.
     *
     * @return array{ok: bool, sent: bool, message: string}
     */
    public function pushMenu(bool $force = false): array
    {
        if (! Journal::enabled()) {
            return ['ok' => true, 'sent' => false, 'message' => 'Sync is not configured.'];
        }
        $fp = $this->menuFingerprint();
        if (! $force && $fp === SyncState::get('menu_fp')) {
            return ['ok' => true, 'sent' => false, 'message' => 'Menu unchanged.'];
        }
        try {
            $res = $this->http()->timeout(15)->post('menu', ['terminal' => (string) config('pos.sync.terminal'), 'fingerprint' => $fp, 'catalog' => app(\App\Services\Catalog\CatalogExporter::class)->export()]);
        } catch (ConnectionException) {
            return ['ok' => false, 'sent' => false, 'message' => 'The back office cannot be reached.'];
        }
        if (! $res->ok() || ! $res->json('ok')) {
            return ['ok' => false, 'sent' => false, 'message' => (string) ($res->json('error') ?: 'The back office answered '.$res->status().'.')];
        }
        SyncState::put('menu_fp', $fp);

        return ['ok' => true, 'sent' => true, 'message' => 'Menu sent: '.(int) $res->json('created').' new in the back office.'];
    }

    private function menuFingerprint(): string
    {
        static $cols = null;   // which tables exist and how to date them, looked up once per process
        $cols ??= collect(['items', 'categories', 'item_prices', 'category_items', 'price_lists', 'modifier_groups', 'size_scales'])
            ->filter(fn ($t) => \Illuminate\Support\Facades\Schema::hasTable($t))->mapWithKeys(fn ($t) => [$t => \Illuminate\Support\Facades\Schema::hasColumn($t, 'updated_at') ? 'updated_at' : 'id'])->all();
        $parts = [];
        foreach ($cols as $t => $col) {
            $r = DB::table($t)->selectRaw("count(*) as n, max($col) as m")->first();
            $parts[] = $t.':'.$r->n.':'.$r->m;
        }

        return md5(implode('|', $parts));
    }

    public function push(): array
    {
        $sent = 0;
        $batch = (int) config('pos.sync.batch', 200);
        while (true) {
            $rows = DB::table('sync_outbox')->whereNull('sent_at')->orderBy('id')->limit($batch)->get();
            if ($rows->isEmpty()) {
                SyncState::put('last_push_at', now()->toIso8601String());

                return ['ok' => true, 'sent' => $sent, 'message' => $sent ? "Sent $sent event(s)." : 'Nothing to send.'];
            }
            $events = $rows->map(fn ($r) => ['event_id' => $r->event_id, 'type' => $r->type, 'occurred_at' => \Illuminate\Support\Carbon::parse($r->occurred_at, 'UTC')->toIso8601String(), 'payload' => json_decode($r->payload, true)])->all();
            try {
                $res = $this->http()->post('events', ['terminal' => (string) config('pos.sync.terminal'), 'events' => $events]);
            } catch (ConnectionException $e) {
                $this->bump($rows->pluck('id')->all(), 'The back office cannot be reached.');

                return $this->fail('push', 'The back office cannot be reached.', ['sent' => $sent]);
            }
            if (! $res->ok() || ! $res->json('ok')) {
                $err = $res->json('error') ?: 'The back office answered '.$res->status().'.';
                $this->bump($rows->pluck('id')->all(), $err);

                return $this->fail('push', $err, ['sent' => $sent]);
            }
            // Accepted and duplicate events are done. A rejected event is malformed for good: keep it, mark why, and do not block the queue.
            $done = array_merge($res->json('accepted', []), $res->json('duplicates', []));
            $rejected = collect($res->json('rejected', []))->keyBy('event_id');
            DB::table('sync_outbox')->whereIn('event_id', $done)->update(['sent_at' => now()]);
            foreach ($rejected as $id => $r) {
                DB::table('sync_outbox')->where('event_id', $id)->update(['sent_at' => now(), 'last_error' => 'Rejected: '.mb_substr((string) ($r['error'] ?? ''), 0, 230)]);
            }
            $handled = count($done) + $rejected->count();
            $sent += count($done);
            if ($handled === 0) {   // the answer accounted for nothing we sent: stop rather than loop
                $this->bump($rows->pluck('id')->all(), 'The back office did not acknowledge the events.');

                return $this->fail('push', 'The back office did not acknowledge the events.', ['sent' => $sent]);
            }
        }
    }

    /** Tells the Back Office how this till is doing. @return bool true when the Back Office asked for a forced sync */
    /**
     * Smart Ops: send the floor as it is right now. One latest snapshot (not queued: an old one is worthless), best effort,
     * and never allowed to make a sync fail. Skipped when nothing changed in the last 4 minutes.
     */
    public function pushLive(): void
    {
        try {
            $snap = \App\Services\SmartOps\LiveOps::snapshot();
            $sig = md5(json_encode(array_diff_key($snap, ['at' => 1])));
            if ($sig === SyncState::get('live_sig') && SyncState::get('live_at') && now()->diffInSeconds(\Illuminate\Support\Carbon::parse(SyncState::get('live_at'))) < 240) {
                return;
            }
            $r = $this->http()->post('live', $snap);
            if ($r->ok()) {
                SyncState::put('live_sig', $sig);
                SyncState::put('live_at', now()->toIso8601String());
            }
        } catch (Throwable $e) {
            // the owner's live view goes stale; trading and the real sync are unaffected
        }
    }

    /**
     * Sends the floor plan as drawn on this till (sections, table names, seats, shapes, places) so the Back Office's online booking shows the
     * restaurant's own layout. Only when it changed (or once an hour); best effort, never fails a sync.
     */
    public function pushFloor(): void
    {
        try {
            $byS = \App\Models\RestaurantTable::orderBy('id')->get()->groupBy('section_id');
            $sections = \App\Models\Section::orderBy('sort_order')->get()->map(fn ($s) => ['code' => $s->external_code, 'name' => $s->name,
                'tables' => ($byS[$s->id] ?? collect())->map(fn ($t) => ['label' => $t->label, 'shape' => $t->shape, 'x' => (float) $t->pos_x, 'y' => (float) $t->pos_y, 'seats' => (int) $t->seats])->values()->all()])
                ->filter(fn ($s) => $s['tables'])->values()->all();
            if (! $sections) {
                return;
            }
            $sig = md5(json_encode($sections));
            if ($sig === SyncState::get('floor_sig') && SyncState::get('floor_at') && now()->diffInMinutes(\Illuminate\Support\Carbon::parse(SyncState::get('floor_at'))) < 60) {
                return;
            }
            if ($this->http()->post('floor', ['sections' => $sections])->ok()) {
                SyncState::put('floor_sig', $sig);
                SyncState::put('floor_at', now()->toIso8601String());
            }
        } catch (Throwable $e) {
            // online booking keeps showing the last plan it had; trading and the real sync are unaffected
        }
    }

    public function heartbeat(): bool
    {
        try {
            $r = $this->http()->post('heartbeat', ['terminal' => (string) config('pos.sync.terminal'), 'app_version' => (string) config('pos.sync.app_version'), 'active_version' => SyncConfig::version(),
                'pending_events' => DB::table('sync_outbox')->whereNull('sent_at')->count(),
                'last_pull_at' => SyncState::get('last_pull_at'), 'last_push_at' => SyncState::get('last_push_at'), 'last_error' => SyncState::get('last_error')]);

            if ($r->ok() && is_array($lic = $r->json('license'))) {
                // The licence state the Back Office reports; kept so the sign-in screen can count down even while this till is offline.
                SyncState::put('license', ['state' => (string) ($lic['state'] ?? ''), 'plan' => $lic['plan'] ?? null, 'expires_at' => $lic['expires_at'] ?? null, 'grace_days' => $lic['grace_days'] ?? null,
                    'message' => isset($lic['message']) ? mb_substr((string) $lic['message'], 0, 250) : null, 'received_at' => now()->toIso8601String(),
                    'modules' => array_key_exists('modules', $lic) && is_array($lic['modules']) ? array_values(array_map('strval', $lic['modules'])) : null, 'terminals' => $lic['terminals'] ?? null]);
                try {
                    app(\App\Plugins\PluginManager::class)->disableUnlicensed();
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            if ($r->ok() && is_array($v = $r->json('versions.pos'))) {
                // What the Back Office learned from the Admin portal about this till's POS version: kept so the sign-in screen can say an update is waiting.
                SyncState::put('version_info', ['state' => (string) ($v['state'] ?? 'unknown'), 'latest' => $v['latest'] ?? null, 'current' => $v['current'] ?? null, 'notes' => isset($v['notes']) ? mb_substr((string) $v['notes'], 0, 300) : null,
                    'required_by' => $v['required_by'] ?? null, 'received_at' => now()->toIso8601String()]);
            }

            if ($r->ok() && is_array($w = $r->json('till_writeoffs'))) {
                foreach ($w as $d) {   // cash shortages the Back Office wrote off: clear them from the cashier's staff account, once each
                    app(\App\Services\Service\HouseAccountService::class)->applyBackOfficeWriteOff((int) ($d['id'] ?? 0), (int) ($d['pos_shift_id'] ?? 0), (int) ($d['amount_cents'] ?? 0));
                }
            }

            if ($r->ok() && is_array($w = $r->json('till_reinstates'))) {
                foreach ($w as $d) {   // write-offs the Back Office undid: put the shortage back on the cashier's staff account, once each
                    app(\App\Services\Service\HouseAccountService::class)->applyBackOfficeReinstatement((int) ($d['id'] ?? 0), (int) ($d['writeoff_id'] ?? 0), (int) ($d['pos_shift_id'] ?? 0), (int) ($d['amount_cents'] ?? 0));
                }
            }

            if ($r->ok() && is_array($m = $r->json('marks'))) {
                SyncState::put('marks_latest', $m);   // what the Back Office holds right now: pulse() downloads when this differs from what was last applied
            }

            if ($r->ok()) {
                SyncState::put('heartbeat_at', now()->toIso8601String());
                SyncState::put('heartbeat_error', null);
            } else {                                       // the Back Office never hears from this till if this fails, so say why
                SyncState::put('heartbeat_error', 'The back office answered '.$r->status().' to the heartbeat'.($r->json('error') ? ': '.mb_substr((string) $r->json('error'), 0, 150) : '.'));
            }

            return $r->ok() && (bool) $r->json('force_sync');
        } catch (Throwable $e) {
            SyncState::put('heartbeat_error', 'The heartbeat failed: '.mb_substr($e->getMessage(), 0, 150));

            return false;                                  // the next run tries again
        }
    }

    /**
     * Real-time link to the Back Office. Called every couple of seconds while the till is online: one small heartbeat (which also keeps the till's green light on in
     * the Back Office), and a download only when the Back Office says something changed (settings, staff, device commands, web orders, bookings), or when a full
     * check is due (every minute, as a safety net). Offline, the heartbeat fails quietly and nothing is lost: the till keeps trading on its own copy.
     *
     * @return array{pulled: bool, reason: string}
     */
    public function pulse(): array
    {
        if (! Journal::enabled() || SyncState::get('fenced')) {
            return ['pulled' => false, 'reason' => 'not connected'];
        }
        $force = $this->heartbeat();
        $latest = SyncState::get('marks_latest');
        $applied = SyncState::get('marks_applied');
        $lastFull = SyncState::get('last_full_pull');
        $due = ! $lastFull || now()->diffInSeconds(\Illuminate\Support\Carbon::parse($lastFull), true) >= 60;
        if (! $force && ! $due && $latest === $applied) {
            return ['pulled' => false, 'reason' => 'nothing changed'];
        }
        $out = $this->run(true, $force, $force);
        if ($out['pull']['ok']) {
            SyncState::put('marks_applied', $latest);
            SyncState::put('last_full_pull', now()->toIso8601String());
        }

        return ['pulled' => true, 'reason' => $force ? 'forced from the Back Office' : ($latest !== $applied ? 'the Back Office changed' : 'routine check')];
    }

    /** @return array{pull: array, push: array} */
    public function run(bool $pull = true, bool $push = true, bool $forced = false): array
    {
        SyncState::put('last_attempt_at', now()->toIso8601String());
        $out = ['pull' => ['ok' => true, 'message' => 'Skipped.'], 'push' => ['ok' => true, 'message' => 'Skipped.']];
        if (SyncState::get('fenced')) {
            $m = 'This till was replaced by a promoted backup till. It no longer syncs.';

            return ['pull' => ['ok' => false, 'message' => $m], 'push' => ['ok' => false, 'message' => $m]];
        }
        if (! Journal::enabled()) {
            return ['pull' => ['ok' => false, 'message' => 'This till is not connected yet. Open Tools, Sync, and paste the sync code from the Back Office.'], 'push' => ['ok' => false, 'message' => 'Sync is not configured.']];
        }
        try {
            $forced && SyncState::put('devices_announced', null);
            DeviceSync::announceAllOnce();   // devices and routing set up here before the Back Office managed them
            return $this->runSteps($pull, $push, $forced, $out);
        } catch (Throwable $e) {                           // never leave the status silent: an unexpected failure is recorded where the Tools screen shows it
            report($e);
            $m = 'Sync stopped unexpectedly: '.mb_substr($e->getMessage(), 0, 180);
            SyncState::put('last_error', $m);
            $out = ['pull' => ['ok' => false, 'message' => $m], 'push' => ['ok' => false, 'message' => $m]];
            SyncState::put('last_result', ['at' => now()->toIso8601String(), 'ok' => false, 'pull' => $m, 'push' => $m]);

            return $out;
        }
    }

    /** @param array{pull: array, push: array} $out @return array{pull: array, push: array} */
    private function runSteps(bool $pull, bool $push, bool $forced, array $out): array
    {
        $pull && $out['pull'] = $this->pull();
        if ($pull && config('pos.sync.staff', true) && $out['pull']['ok']) {
            $st = $this->pullStaff();
            $out['pull']['message'] .= ' '.$st['message'];
            $out['pull']['ok'] = $st['ok'];
        }
        $pull && $out['pull']['ok'] && $this->runCommands();
        $pull && $out['pull']['ok'] && config('pos.sync.online_orders', true) && app(OnlineOrderSync::class)->run(fn () => $this->http());
        if ($pull && config('pos.sync.bookings', true)) {
            $bk = $this->pullBookings();
            $out['pull']['message'] .= ' '.$bk['message'];                  // a failed bookings pull never fails the configuration pull: bookings are a convenience offline
        }
        $push && $out['push'] = $this->push();
        $push && $this->pushLive();
        $push && $this->pushFloor();
        if ($out['pull']['ok'] && $out['push']['ok']) {
            SyncState::put('last_error', null);
        }
        SyncState::put('last_result', ['at' => now()->toIso8601String(), 'ok' => $out['pull']['ok'] && $out['push']['ok'], 'pull' => $out['pull']['message'], 'push' => $out['push']['message']]);
        // "Force sync" pressed in the Back Office arrives with the heartbeat answer: sync everything once more right now.
        if ($this->heartbeat() && ! $forced) {
            return $this->run(true, true, true);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        return [
            'configured' => Journal::enabled(), 'terminal' => config('pos.sync.terminal'), 'applied_version' => SyncState::get('applied_version'),
            'last_attempt_at' => SyncState::get('last_attempt_at'), 'last_pull_at' => SyncState::get('last_pull_at'), 'staff_pulled_at' => SyncState::get('staff_pulled_at'), 'last_push_at' => SyncState::get('last_push_at'), 'last_error' => SyncState::get('last_error'), 'warnings' => SyncState::get('warnings', []),
            'last_result' => SyncState::get('last_result'), 'nothing_published' => (bool) SyncState::get('nothing_published', false), 'heartbeat_at' => SyncState::get('heartbeat_at'), 'heartbeat_error' => SyncState::get('heartbeat_error'),
            'queued' => DB::table('sync_outbox')->whereNull('sent_at')->count(), 'rejected' => DB::table('sync_outbox')->where('last_error', 'like', 'Rejected:%')->count(),
            'oldest_queued_at' => DB::table('sync_outbox')->whereNull('sent_at')->min('created_at'),
        ];
    }

    private function ackPending(): void
    {
        $v = SyncState::get('ack_pending');
        if ($v) {
            $this->ack((int) $v, 'applied', null);
        }
    }

    private function ack(int $version, string $result, ?string $error): void
    {
        try {
            $r = $this->http()->post('ack', ['terminal' => (string) config('pos.sync.terminal'), 'version' => $version, 'result' => $result, 'error' => $error]);
            if ($r->ok() && $result === 'applied') {
                SyncState::put('ack_pending', null);
            }
        } catch (Throwable) {
            // stays pending; acknowledged on the next successful pull
        }
    }

    /** @param list<int> $ids */
    private function bump(array $ids, string $error): void
    {
        DB::table('sync_outbox')->whereIn('id', $ids)->update(['attempts' => DB::raw('attempts + 1'), 'last_error' => mb_substr($error, 0, 250)]);
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private function fail(string $step, string $message, array $extra = []): array
    {
        SyncState::put('last_error', "$step: $message");

        return ['ok' => false, 'message' => $message] + $extra + ['version' => SyncConfig::version()];
    }
}
