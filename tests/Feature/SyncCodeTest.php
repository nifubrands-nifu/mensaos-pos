<?php

namespace Tests\Feature;

use App\Services\Auth\DefaultAdmin;
use App\Services\Hub\Install;
use Illuminate\Support\Facades\Http;

/** Connecting a till with the sync code from the Back Office, and explaining why it is not syncing. */
class SyncCodeTest extends PosApiTestCase
{
    private function code(string $url = 'https://bo.test', string $key = 'ABCD2345EFGH'): string
    {
        return 'MOS1-'.rtrim(strtr(base64_encode(json_encode(['u' => $url, 'c' => $key, 's' => 'MAIN'])), '+/', '-_'), '=');
    }

    public function test_a_sync_code_is_read_and_a_damaged_one_is_refused(): void
    {
        $p = Install::parseSyncCode("  ".$this->code()."\n");
        $this->assertSame('https://bo.test', $p['url']);
        $this->assertSame('ABCD2345EFGH', $p['code']);
        $this->assertNull(Install::parseSyncCode('ABCD2345EFGH'));
        $this->expectException(\App\Exceptions\ApiException::class);
        Install::parseSyncCode('MOS1-%%%%');
    }

    public function test_the_sync_code_alone_connects_the_till_and_the_setup_wins_over_env(): void
    {
        config(['pos.sync.url' => 'http://wrong.test', 'pos.sync.token' => 'stale']);
        $this->fakeHttp(['bo.test/api/v1/activate' => Http::response(['ok' => true, 'token' => 'bo_new', 'terminal' => 'POS-1', 'site' => ['code' => 'MAIN', 'name' => 'Main']]), '*' => Http::response(['ok' => true, 'up_to_date' => true])]);
        $this->postJson('/api/install/activate', ['code' => $this->code(), 'terminal' => 'POS-1'])->assertOk()->assertJsonPath('status.activated', true);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v1/activate') && $r['code'] === 'ABCD2345EFGH');
        config(['pos.sync.url' => 'http://wrong.test', 'pos.sync.token' => 'stale']);
        Install::applyToRuntime();
        $this->assertSame('bo_new', config('pos.sync.token'));
        $this->assertSame('https://bo.test', rtrim(config('pos.sync.url'), '/'));
    }

    public function test_a_used_code_gives_a_plain_message(): void
    {
        $this->fakeHttp(['*/api/v1/activate' => Http::response(['ok' => false, 'error' => 'That code was already used.', 'code' => 'CODE_USED'], 422)]);
        $this->postJson('/api/install/activate', ['code' => $this->code()])->assertStatus(422)->assertJsonPath('code', 'CODE_USED');
    }

    public function test_the_connection_test_says_why_it_is_not_syncing(): void
    {
        $admin = DefaultAdmin::ensure();
        config(['pos.sync.url' => '', 'pos.sync.token' => '']);
        $this->assertSame('setup', Install::diagnose()['step']);
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bad']);
        $this->fakeHttp(['bo.test/up' => Http::response('ok'), 'bo.test/api/v1/sync/config*' => Http::response(['ok' => false, 'code' => 'UNAUTHENTICATED'], 401)]);
        $d = Install::diagnose();
        $this->assertFalse($d['ok']);
        $this->assertStringContainsString('new sync code', $d['message']);
        $this->fakeHttp(['bo.test/up' => Http::response('ok'), 'bo.test/api/v1/sync/config*' => Http::response(['ok' => true])]);
        $this->actingAs($admin)->postJson('/api/tools/sync/test')->assertOk()->assertJsonPath('ok', true);
    }

    /** The response middleware once called a Laravel method on a raw PSR-7 response and broke every sync with "Call to undefined method status()". */
    public function test_a_normal_pull_and_a_409_both_pass_through_the_response_middleware(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_x', 'pos.sync.terminal' => 'T1']);
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response(['ok' => true, 'up_to_date' => true, 'version' => null])]);
        $r = app(\App\Services\Sync\SyncService::class)->pull();
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertNotNull(\App\Services\Sync\SyncState::get('last_pull_at'));
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response(['ok' => false, 'code' => 'STALE_PRIMARY', 'error' => 'Replaced.'], 409)]);
        $r = app(\App\Services\Sync\SyncService::class)->pull();
        $this->assertFalse($r['ok']);
        $this->assertTrue((bool) \App\Services\Sync\SyncState::get('fenced'));
    }

    public function test_a_back_office_with_nothing_published_is_reported_as_such_not_as_connected(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_x', 'pos.sync.terminal' => 'T1']);
        $this->fakeHttp(['bo.test/api/v1/sync/*' => Http::response(['ok' => true, 'up_to_date' => true, 'version' => null, 'message' => 'Nothing has been published yet.'])]);
        $r = app(\App\Services\Sync\SyncService::class)->run();
        $this->assertTrue($r['pull']['ok']);
        $st = app(\App\Services\Sync\SyncService::class)->status();
        $this->assertTrue($st['nothing_published']);
        $this->assertNotNull($st['last_result']);
        $this->assertNotNull($st['heartbeat_at']);
    }

    public function test_the_heartbeat_keeps_the_pos_version_state_the_back_office_reports(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_x', 'pos.sync.terminal' => 'T1']);
        $this->fakeHttp(['bo.test/api/v1/sync/heartbeat' => Http::response(['ok' => true, 'force_sync' => false, 'versions' => ['pos' => ['state' => 'update_available', 'latest' => '2026.12.9', 'current' => '2026.12.2', 'notes' => 'New guest prompt', 'required_by' => null]]])]);
        $this->assertFalse(app(\App\Services\Sync\SyncService::class)->heartbeat());
        $v = \App\Services\Sync\SyncState::get('version_info');
        $this->assertSame('update_available', $v['state']);
        $this->assertSame('2026.12.9', $v['latest']);
        $this->assertNotNull($v['received_at']);
    }

}
