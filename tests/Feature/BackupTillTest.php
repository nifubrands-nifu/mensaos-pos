<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Services\Hub\Install;
use App\Services\Hub\Pairing;
use App\Services\Hub\Replica;
use App\Services\Sync\SyncService;
use App\Services\Sync\SyncState;
use Illuminate\Support\Facades\Http;

/** A backup till: who may copy the database, the epoch that fences the old main till, and promotion. */
class BackupTillTest extends PosApiTestCase
{
    private const LAN = ['REMOTE_ADDR' => '192.168.1.60'];

    private function device(string $kind): string
    {
        return Pairing::redeem(Pairing::newCode($kind, null), ucfirst($kind), '192.168.1.60')['token'];
    }

    public function test_only_a_backup_device_may_copy_the_database(): void
    {
        $waiter = $this->device('waiter');
        foreach (['hub/replica/manifest', 'hub/replica/snapshot', 'hub/replica/pki'] as $p) {
            $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $waiter)->getJson("/api/$p")->assertStatus(403)->assertJsonPath('code', 'BACKUP_ONLY');
            $this->getJson("/api/$p")->assertStatus(403)->assertJsonPath('code', 'BACKUP_ONLY');             // the main till's own window is not a backup either
            $this->flushHeaders();
            $this->withServerVariables(self::LAN)->getJson("/api/$p")->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
        }
        // a backup device passes the guard (the test database is in memory, so the copy itself is refused for that reason)
        $backup = $this->device('backup');
        $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $backup)->getJson('/api/hub/replica/manifest')->assertStatus(422)->assertJsonPath('code', 'NOT_SQLITE');
    }

    public function test_backup_registers_its_address_and_clients_learn_it_from_ping(): void
    {
        $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $this->device('backup'))->postJson('/api/hub/replica/register', ['url' => 'https://192.168.1.21:8443'])->assertOk();
        $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $this->device('terminal'))->getJson('/api/hub/ping')->assertOk()
            ->assertJsonPath('backup_url', 'https://192.168.1.21:8443')->assertJsonPath('epoch', 1)->assertJsonPath('role', 'primary');
        $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $this->device('backup'))->postJson('/api/hub/replica/register', ['url' => 'http://evil'])->assertStatus(422);
    }

    public function test_promotion_raises_the_epoch_and_clears_the_old_state(): void
    {
        SyncState::put('fenced', true);
        SyncState::put('hub_backup_url', 'https://192.168.1.21:8443');
        $this->assertSame(2, Replica::promote());
        $this->assertFalse((bool) SyncState::get('fenced'));
        $this->assertNull(SyncState::get('hub_backup_url'));
        $this->assertSame(3, Replica::promote());
    }

    public function test_epoch_is_sent_to_the_cloud_and_a_stale_answer_fences_the_till(): void
    {
        config(['pos.sync.url' => 'https://acme.example.com', 'pos.sync.token' => 'bo_x']);
        SyncState::put('hub_epoch', 1);
        $this->fakeHttp(['*' => Http::response(['ok' => false, 'error' => 'This till has been replaced.', 'code' => 'STALE_PRIMARY'], 409)]);
        $r = app(SyncService::class)->run();
        $this->assertFalse($r['pull']['ok']);
        $this->assertTrue((bool) SyncState::get('fenced'));
        Http::assertSent(fn ($req) => $req->hasHeader('X-Primary-Epoch', '1'));
        $this->assertTrue(Install::status()['fenced']);
        // once fenced it does not talk to the cloud again
        $this->fakeHttp();
        $r = app(SyncService::class)->run();
        $this->assertStringContainsString('replaced', $r['push']['message']);
        Http::assertNothingSent();
    }

    public function test_manager_can_make_a_backup_pairing_code(): void
    {
        $kerry = Staff::where('name', 'like', 'Kerry%')->firstOrFail();
        $this->signIn($kerry)->postJson('/api/hub/pair-code', ['kind' => 'backup'])->assertOk()->assertJsonPath('expires_in', 600);
    }
}
