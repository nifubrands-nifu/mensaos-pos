<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PrintJob;
use App\Models\Catalog\Item;
use App\Services\Kds\KdsCodes;
use App\Services\Sync\StaffApplier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Kitchen team from the Back Office, KDS codes and roles, and the kitchen shift that gates cooking. */
class KdsTeamTest extends PosApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        DB::table('staff')->where('id', $this->staff('Kerry')->id)->update(['pin_hash' => Hash::make('4821'), 'department_name' => 'Kitchen', 'department_code' => 'KIT', 'external_code' => 'EMP-1']);
        DB::table('staff')->where('id', $this->staff('James')->id)->update(['pin_hash' => Hash::make('7390'), 'department_name' => 'Front of house', 'external_code' => 'EMP-2']);
        foreach (['Kerry', 'James'] as $n) {
            app(\App\Services\Attendance\AttendanceService::class)->record($this->staff($n)->id, \App\Models\AttendanceEvent::CLOCK_IN);
        }
    }

    private function ticket(): PrintJob
    {
        $o = $this->signIn('James')->postJson('/api/tabs/create', ['tab_name' => 'kds', 'guest_count' => 2])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('James')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('James')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        return PrintJob::where('order_id', $o)->where('kind', 'kitchen')->firstOrFail();
    }

    public function test_an_order_shows_on_the_board_before_the_shift_but_cannot_be_taken(): void
    {
        $job = $this->ticket();                                                       // posted with no kitchen shift
        $b = $this->getJson('/api/station/kds/data/live')->assertOk();
        $this->assertFalse($b->json('board.kds.shift.open'));
        $this->assertContains($job->id, collect($b->json('board.tickets'))->pluck('id')->all());
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertStatus(409)->assertJsonPath('code', 'SHIFT_NOT_STARTED');

        $this->postJson('/api/station/kds/shift/start', ['code' => '0000'])->assertStatus(401);               // the shift needs a real code
        $this->postJson('/api/station/kds/shift/start', ['code' => '7390'])->assertStatus(403);               // a server with no KDS code cannot start it
        $this->postJson('/api/station/kds/shift/start', ['code' => '4821'])->assertOk()->assertJsonPath('shift.open', true);
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertOk();
    }

    public function test_the_wait_counts_from_the_shift_start_not_from_the_order(): void
    {
        $job = $this->ticket();
        DB::table('print_jobs')->where('id', $job->id)->update(['created_at' => now()->subMinutes(50)]);
        DB::table('kds_shifts')->insert(['started_by' => $this->staff('Kerry')->id, 'started_at' => now()->subMinutes(2), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertOk();
        $this->assertLessThan(400, (int) DB::table('print_jobs')->where('id', $job->id)->value('wait_sec'));
    }

    public function test_only_the_starter_a_head_chef_or_a_manager_ends_the_shift(): void
    {
        $this->postJson('/api/station/kds/shift/start', ['code' => '4821'])->assertOk();
        $k = app(KdsCodes::class);
        $k->set($this->staff('James'), '1357');                                         // a code holder who did not start it
        $this->postJson('/api/station/kds/shift/end', ['code' => '1357'])->assertStatus(403);
        DB::table('kds_codes')->where('staff_id', $this->staff('James')->id)->update(['role' => 'head']);
        $this->postJson('/api/station/kds/shift/end', ['code' => '1357'])->assertOk()->assertJsonPath('shift.open', false);
    }

    public function test_only_kitchen_department_people_can_be_given_a_code_and_a_manager_assigns_it(): void
    {
        DB::table('staff_permissions')->updateOrInsert(['staff_id' => $this->staff('Kerry')->id, 'permission_code' => 'KDS_MANAGE'], []);
        $james = $this->staff('James')->id;
        $this->postJson('/api/station/kds/codes/assign', ['code' => '4821', 'target_id' => $james, 'new_code' => '2468'])->assertStatus(422)->assertJsonPath('code', 'NOT_KITCHEN');
        DB::table('staff')->where('id', $james)->update(['department_name' => 'kitchen']);                  // the Back Office moved him; case does not matter
        $this->postJson('/api/station/kds/codes/assign', ['code' => '4821', 'target_id' => $james, 'new_code' => '2468', 'role' => 'head'])->assertOk();
        $this->assertSame('head', app(KdsCodes::class)->role($james));
        $team = $this->getJson('/api/station/kds/data/settings')->assertOk()->json('kitchen_staff');
        $this->assertEqualsCanonicalizing(['Kerry', 'James'], array_column($team, 'name'));
        $this->postJson('/api/station/kds/codes/assign', ['code' => '4821', 'target_id' => $james, 'new_code' => '2468'])->assertOk();     // same code, same person: fine
    }

    public function test_a_manager_can_use_the_pos_pin_for_the_first_assignment(): void
    {
        DB::table('staff_permissions')->updateOrInsert(['staff_id' => $this->staff('Kerry')->id, 'permission_code' => 'KDS_MANAGE'], []);
        $this->postJson('/api/station/kds/codes/assign', ['code' => '4821', 'target_id' => $this->staff('Kerry')->id, 'new_code' => '9753'])->assertOk();
        $this->assertTrue(app(KdsCodes::class)->hasCode($this->staff('Kerry')->id));
    }

    public function test_the_head_chef_opens_reports_and_any_code_holder_makes_a_batch(): void
    {
        $this->postJson('/api/station/kds/shift/start', ['code' => '4821'])->assertOk();
        $james = $this->staff('James');
        DB::table('staff')->where('id', $james->id)->update(['department_name' => 'Kitchen']);
        app(KdsCodes::class)->assign($james->fresh(), '1357', 'chef', $this->staff('Kerry')->id);
        $this->postJson('/api/station/kds/data/unlock', ['code' => '1357'])->assertStatus(403);               // a plain chef: no reports
        $pid = DB::table('kds_prep_items')->insertGetId(['name' => 'Salad', 'unit' => 'kg', 'batch_qty' => 1, 'shelf_life_sec' => 7200, 'inputs' => '[]', 'steps' => '[]', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/station/kds/batches', ['code' => '1357', 'prep_item_id' => $pid, 'qty' => 2])->assertOk();     // no KITCHEN_COOK needed, the code is the authority
        DB::table('kds_codes')->where('staff_id', $james->id)->update(['role' => 'head']);
        $this->postJson('/api/station/kds/data/unlock', ['code' => '1357'])->assertOk()->assertJsonPath('by', $james->name);
    }

    public function test_own_code_is_for_the_kitchen_team_only(): void
    {
        $this->postJson('/api/station/kds/codes/own', ['pin' => '7390', 'new_code' => '2468'])->assertStatus(403)->assertJsonPath('code', 'NOT_KITCHEN');
        $this->postJson('/api/station/kds/codes/own', ['pin' => '4821', 'new_code' => '2468'])->assertOk();
    }

    public function test_the_department_from_the_back_office_is_stored_on_the_person(): void
    {
        app(StaffApplier::class)->apply([['code' => 'EMP-9', 'name' => 'Chef Moses', 'role' => 'server', 'permissions' => [], 'pin_hash' => Hash::make('5566'), 'is_active' => true, 'department' => ['code' => 'KIT', 'name' => 'Kitchen']]]);
        $s = \App\Models\Staff::where('external_code', 'EMP-9')->firstOrFail();
        $this->assertSame('Kitchen', $s->department_name);
        $this->assertTrue(app(KdsCodes::class)->isKitchen($s));
        app(StaffApplier::class)->apply([['code' => 'EMP-9', 'name' => 'Chef Moses', 'role' => 'server', 'permissions' => [], 'pin_hash' => Hash::make('5566'), 'is_active' => true, 'department' => null]]);
        $this->assertNull($s->fresh()->department_name);
    }

    public function test_the_sync_tick_runs_a_sync_once_and_is_quiet_when_not_configured(): void
    {
        config(['pos.sync.url' => '', 'pos.sync.token' => '']);
        $this->postJson('/api/sync/tick')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('ran', false);
    }

    public function test_the_connection_light_follows_what_is_waiting_and_what_failed(): void
    {
        config(['pos.sync.url' => '', 'pos.sync.token' => '']);
        $this->postJson('/api/sync/tick')->assertOk()->assertJsonPath('light', 'grey');

        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'tok', 'pos.sync.auto' => false]);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([], 500)]);
        \App\Services\Sync\SyncState::put('scheduler_at', now()->toIso8601String());
        \App\Services\Sync\SyncState::put('last_pull_at', now()->toIso8601String());
        $this->postJson('/api/sync/tick')->assertOk()->assertJsonPath('light', 'green')->assertJsonPath('scheduler', true);
        \Illuminate\Support\Facades\DB::table('sync_outbox')->insert(['event_id' => 'e1', 'type' => 'order.closed', 'occurred_at' => now(), 'payload' => '{}']);
        $this->postJson('/api/sync/tick')->assertOk()->assertJsonPath('light', 'amber')->assertJsonPath('queued', 1);
        \App\Services\Sync\SyncState::put('last_pull_at', now()->subMinutes(10)->toIso8601String());
        \App\Services\Sync\SyncState::put('last_push_at', null);
        \App\Services\Sync\SyncState::put('last_error', 'pull: timeout');
        $this->postJson('/api/sync/tick')->assertOk()->assertJsonPath('light', 'red');
    }
}
