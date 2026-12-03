<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Services\Auth\DefaultAdmin;
use App\Services\Hub\Install;
use App\Services\Sync\StaffApplier;
use App\Services\Sync\SyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/** First-run setup, the default Admin, username sign-in, and Force sync. */
class SetupAdminSyncTest extends PosApiTestCase
{
    public function test_default_admin_is_created_once_with_every_permission(): void
    {
        $a = DefaultAdmin::ensure();
        DefaultAdmin::ensure();
        $this->assertSame(1, Staff::where('username', 'Admin')->count());
        $this->assertTrue(Hash::check('Mentoruser@47', $a->password_hash));
        $this->assertTrue($a->attendance_exempt);
        $this->assertSame(\App\Models\Permission::count(), DB::table('staff_permissions')->where('staff_id', $a->id)->count());
    }

    public function test_admin_signs_in_with_username_and_needs_no_clock_in(): void
    {
        DefaultAdmin::ensure();
        $this->postJson('/api/auth/login-password', ['username' => 'Admin', 'password' => 'wrong'])->assertStatus(401);
        $this->postJson('/api/auth/login-password', ['username' => 'Admin', 'password' => 'Mentoruser@47'])->assertOk()->assertJsonPath('staff.name', 'Admin');
        // an employee with a password but not exempt must still clock in
        $s = Staff::where('name', 'Kerry')->firstOrFail();
        $s->forceFill(['username' => 'kerry', 'password_hash' => Hash::make('Secret-123')])->save();
        DB::table('attendance_sessions')->where('staff_id', $s->id)->update(['active_staff_id' => null, 'clock_out_at' => now()]);
        $this->postJson('/api/auth/login-password', ['username' => 'kerry', 'password' => 'Secret-123'])->assertStatus(403)->assertJsonPath('code', 'ATTENDANCE_REQUIRED');
    }

    public function test_exempt_admin_passes_the_attendance_gate_on_protected_routes(): void
    {
        $admin = DefaultAdmin::ensure();
        $this->actingAs($admin)->getJson('/api/tools/sync')->assertOk()->assertJsonPath('install.activated', false);
    }

    public function test_connect_by_back_office_login_stores_the_token(): void
    {
        Http::fake(['*/api/v1/connect' => Http::response(['ok' => true, 'token' => 'bo_tok', 'terminal' => 'POS-1', 'site' => ['code' => 'MAIN', 'name' => 'Main site']]), '*' => Http::response(['ok' => true, 'up_to_date' => true])]);
        $this->getJson('/api/install/status')->assertJsonPath('configured', false)->assertJsonPath('default_cloud_url', 'http://localhost:8000');
        $this->postJson('/api/install/connect', ['cloud_url' => 'http://localhost:8000', 'username' => 'Admin', 'password' => 'Mentoruser@47'])
            ->assertOk()->assertJsonPath('status.activated', true)->assertJsonMissingPath('status.token');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v1/connect') && $r['username'] === 'Admin');
        $this->assertSame('bo_tok', config('pos.sync.token'));
        $this->getJson('/api/install/status')->assertJsonPath('configured', true);
        $this->postJson('/api/install/connect', ['cloud_url' => 'http://localhost:8000', 'username' => 'Admin', 'password' => 'x'])->assertStatus(409);
    }

    public function test_setup_makes_no_user_and_the_system_admin_comes_from_the_back_office(): void
    {
        Http::fake(['*/api/v1/connect' => Http::response(['ok' => true, 'token' => 'bo_tok', 'terminal' => 'POS-1', 'site' => ['code' => 'MAIN', 'name' => 'Main site']]), '*' => Http::response(['ok' => true, 'up_to_date' => true])]);
        $this->postJson('/api/install/connect', ['cloud_url' => 'http://localhost:8000', 'username' => 'Admin', 'password' => 'Mentoruser@47', 'admin_pin' => '4821'])->assertOk();
        $this->assertSame(0, Staff::where('username', 'Admin')->count());            // the till made nobody, and ignored the PIN it was offered

        $hash = Hash::make('Mentoruser@47');
        (new StaffApplier)->apply([['code' => 'USR-1', 'name' => 'System Admin', 'role' => 'manager', 'permissions' => ['REFUND'], 'pin_hash' => null, 'is_active' => true, 'username' => 'Admin', 'password_hash' => $hash, 'attendance_exempt' => true],
            ['code' => 'USR-2', 'name' => 'Cashier', 'role' => 'server', 'permissions' => [], 'pin_hash' => Hash::make('1234'), 'is_active' => true, 'username' => 'cash', 'password_hash' => Hash::make('x'), 'attendance_exempt' => false]]);
        $this->postJson('/api/auth/login-password', ['username' => 'Admin', 'password' => 'Mentoruser@47'])->assertOk()->assertJsonPath('staff.name', 'System Admin');
        $this->postJson('/api/auth/logout');
        $this->postJson('/api/auth/login-password', ['username' => 'cash', 'password' => 'x'])->assertStatus(403)->assertJsonPath('code', 'PIN_ONLY');
    }

    public function test_wrong_login_or_unreachable_server_is_reported(): void
    {
        Http::fake(['*' => Http::response(['ok' => false, 'error' => 'Wrong username or password.', 'code' => 'BAD_LOGIN'], 401)]);
        $this->postJson('/api/install/connect', ['cloud_url' => 'http://localhost:8000', 'username' => 'Admin', 'password' => 'x'])->assertStatus(422)->assertJsonPath('code', 'BAD_LOGIN');
        $this->assertNull(Install::state());
    }

    public function test_synced_admin_adopts_the_local_admin_and_takes_the_back_office_password(): void
    {
        DefaultAdmin::ensure();
        $hash = Hash::make('Changed-In-BO-1');
        $row = ['code' => 'USR-1', 'name' => 'Admin', 'role' => 'manager', 'permissions' => ['REFUND'], 'pin_hash' => null, 'is_active' => true, 'username' => 'Admin', 'password_hash' => $hash, 'attendance_exempt' => true];
        (new StaffApplier)->apply([$row]);
        (new StaffApplier)->apply([$row]);
        $this->assertSame(1, Staff::where('username', 'Admin')->count());
        $a = Staff::where('username', 'Admin')->firstOrFail();
        $this->assertSame('USR-1', $a->external_code);
        $this->assertTrue(Hash::check('Changed-In-BO-1', $a->password_hash));
        $this->assertFalse(Hash::check('Mentoruser@47', $a->password_hash));
        // a till-only user from the Back Office arrives with a PIN and no username
        (new StaffApplier)->apply([$row, ['code' => 'USR-2', 'name' => 'Till Only', 'role' => 'server', 'permissions' => [], 'pin_hash' => Hash::make('4829'), 'is_active' => true]]);
        $t = Staff::where('external_code', 'USR-2')->firstOrFail();
        $this->assertNull($t->username);
        $this->assertTrue($t->is_active);
    }

    public function test_force_sync_from_back_office_runs_a_second_full_sync(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
        $beats = 0;
        Http::fake(function ($r) use (&$beats) {
            if (str_ends_with($r->url(), '/heartbeat')) {
                return Http::response(['ok' => true, 'force_sync' => ++$beats === 1]);
            }

            return Http::response(['ok' => true, 'up_to_date' => true, 'checksum' => 'x', 'staff' => [], 'bookings' => []]);
        });
        app(SyncService::class)->run();
        $this->assertSame(2, $beats);                         // forced once, never in a loop
    }

    public function test_tools_force_sync_endpoint_and_pages(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret']);
        Http::fake(['*/heartbeat' => Http::response(['ok' => true, 'force_sync' => false]), '*' => Http::response(['ok' => true, 'up_to_date' => true, 'checksum' => 'x', 'staff' => [], 'bookings' => []])]);
        $this->actingAs(DefaultAdmin::ensure())->postJson('/api/tools/sync/force')->assertOk()->assertJsonStructure(['result' => ['pull', 'push'], 'sync' => ['queued']]);
        $this->get('/setup')->assertOk()->assertSee('Server connection setup');
        $this->get('/')->assertOk()->assertSee('login-admin.js', false);
    }

    public function test_the_cloud_address_from_the_environment_fills_in_and_locks_the_setup_screen(): void
    {
        config(['pos.setup_default_url' => 'https://acme.mensaos.example', 'pos.cloud_locked' => true]);
        $this->getJson('/api/install/status')->assertOk()->assertJsonPath('default_cloud_url', 'https://acme.mensaos.example')->assertJsonPath('cloud_locked', true);
    }
}
