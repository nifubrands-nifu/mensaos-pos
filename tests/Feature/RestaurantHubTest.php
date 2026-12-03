<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Services\Hub\Install;
use App\Services\Hub\Pairing;
use Illuminate\Support\Facades\Http;

/** Cloud activation, pairing of phones and tills, and the guard that keeps unpaired machines out. */
class RestaurantHubTest extends PosApiTestCase
{
    private const LAN = ['REMOTE_ADDR' => '192.168.1.50'];

    private function fakeCloud(int $status = 200): void
    {
        $this->fakeHttp(['*/api/v1/activate' => Http::response($status === 200
            ? ['ok' => true, 'token' => 'bo_secrettoken', 'terminal' => 'FRONT-1', 'site' => ['code' => 'MAIN', 'name' => 'Main']]
            : ['ok' => false, 'error' => 'That activation code is not valid.', 'code' => 'BAD_CODE'], $status), '*' => Http::response(['ok' => true, 'up_to_date' => true])]);
    }

    public function test_activation_stores_the_token_and_overlays_the_sync_config(): void
    {
        $this->fakeCloud();
        $this->postJson('/api/install/activate', ['cloud_url' => 'https://acme.example.com/', 'code' => 'K7QM-4XHD-92TB', 'terminal' => 'FRONT-1'])
            ->assertOk()->assertJsonPath('status.activated', true)->assertJsonPath('status.site.code', 'MAIN')->assertJsonMissingPath('status.token');
        $this->assertSame('https://acme.example.com', config('pos.sync.url'));
        $this->assertSame('bo_secrettoken', config('pos.sync.token'));
        $this->assertSame('FRONT-1', config('pos.sync.terminal'));
        $this->getJson('/api/install/status')->assertOk()->assertJsonPath('activated', true)->assertJsonMissingPath('token');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v1/activate') && $r['code'] === 'K7QM-4XHD-92TB');
    }

    public function test_bad_code_cloud_address_and_second_activation_are_refused(): void
    {
        $this->fakeCloud(422);
        $this->postJson('/api/install/activate', ['cloud_url' => 'https://acme.example.com', 'code' => 'WRONG'])->assertStatus(422)->assertJsonPath('code', 'BAD_CODE');
        $this->assertNull(Install::state());
        $this->postJson('/api/install/activate', ['cloud_url' => 'http://acme.example.com', 'code' => 'X'])->assertStatus(422)->assertJsonPath('code', 'BAD_VALUE');
        $this->postJson('/api/install/activate', ['cloud_url' => 'not a url', 'code' => 'X'])->assertStatus(422);
        $this->fakeCloud();
        $this->postJson('/api/install/activate', ['cloud_url' => 'https://acme.example.com', 'code' => 'GOOD'])->assertOk();
        $this->postJson('/api/install/activate', ['cloud_url' => 'https://acme.example.com', 'code' => 'GOOD2'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_ACTIVATED');
    }

    public function test_setup_is_refused_from_another_machine(): void
    {
        $this->fakeCloud();
        $this->withServerVariables(self::LAN)->postJson('/api/install/activate', ['cloud_url' => 'https://acme.example.com', 'code' => 'GOOD'])->assertStatus(403)->assertJsonPath('code', 'LOCAL_ONLY');
        $this->assertNull(Install::state());
    }

    public function test_a_phone_pairs_with_a_one_time_code_and_then_works(): void
    {
        $kerry = Staff::where('name', 'like', 'Kerry%')->firstOrFail();
        $code = $this->signIn($kerry)->postJson('/api/hub/pair-code', ['kind' => 'waiter'])->assertOk()->assertJsonPath('expires_in', 600)->json('code');
        // before pairing the phone is turned away from anything that matters, but may reach the handshake
        $this->withServerVariables(self::LAN)->getJson('/api/catalog/menu')->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
        $this->withServerVariables(self::LAN)->getJson('/api/hub/ping')->assertOk()->assertJsonPath('paired', false);
        $token = $this->withServerVariables(self::LAN)->postJson('/api/hub/pair', ['code' => strtolower($code), 'name' => 'Lily phone'])->assertOk()->assertJsonPath('device.kind', 'waiter')->json('token');
        $this->assertStringStartsWith('dv_', $token);
        $this->withServerVariables(self::LAN)->postJson('/api/hub/pair', ['code' => $code])->assertStatus(422)->assertJsonPath('code', 'BAD_CODE');   // one time
        $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $token)->getJson('/api/hub/ping')->assertOk()->assertJsonPath('paired', true)->assertJsonPath('device.name', 'Lily phone');
        $this->assertNotSame('DEVICE_NOT_PAIRED', $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $token)->getJson('/api/catalog/menu')->json('code'));   // past the guard: the ordinary sign-in applies
        $this->assertDatabaseHas('hub_devices', ['name' => 'Lily phone', 'last_ip' => '192.168.1.50']);
        $this->assertDatabaseMissing('hub_devices', ['token_hash' => $token]);   // only the hash is stored
    }

    public function test_revoked_and_expired_codes_and_devices_are_shut_out(): void
    {
        $code = Pairing::newCode('stock', null);
        $this->travel(11)->minutes();
        $this->withServerVariables(self::LAN)->postJson('/api/hub/pair', ['code' => $code])->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');
        $this->travelBack();
        $t = Pairing::redeem(Pairing::newCode('owner', null), 'Boss', '192.168.1.9')['token'];
        $kerry = Staff::where('name', 'like', 'Kerry%')->firstOrFail();
        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);   // the LAN address from above must not follow Kerry
        $id = $this->signIn($kerry)->getJson('/api/hub/devices')->assertOk()->json('devices.0.id');
        $this->signIn($kerry)->deleteJson("/api/hub/devices/$id")->assertOk();
        $this->withServerVariables(self::LAN)->withHeader('X-Device-Token', $t)->getJson('/api/catalog/menu')->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
    }

    public function test_gateway_header_is_believed_only_from_this_machine(): void
    {
        // the desktop gateway reports the real caller; a phone behind it is not "local"
        $this->withHeader('X-Hub-Client-Ip', '192.168.1.77')->getJson('/api/catalog/menu')->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
        // a phone cannot claim to be local by sending the header itself
        $this->withServerVariables(self::LAN)->withHeader('X-Hub-Client-Ip', '127.0.0.1')->getJson('/api/catalog/menu')->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
        // the till's own window (no header) is trusted
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);   // server variables stay set for the rest of the test
        $this->flushHeaders();
        $this->getJson('/api/hub/ping')->assertOk()->assertJsonPath('local', true);
    }

    public function test_staff_without_device_permission_cannot_make_codes(): void
    {
        $server = Staff::where('name', 'like', 'James%')->firstOrFail();
        $this->signIn($server)->postJson('/api/hub/pair-code', ['kind' => 'waiter'])->assertStatus(403);
    }
}
