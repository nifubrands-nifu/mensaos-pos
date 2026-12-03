<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Services\Kds\Batches;
use App\Services\Kds\KdsSettings;
use App\Services\Kds\Load;
use App\Services\Kds\Standards;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** KDS guide: standards, the two-stage bump with a personal code, classification, load level, batches and rights. */
class KdsTest extends PosApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('kds_shifts')->insert(['started_by' => 1, 'started_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);   // the kitchen shift is open
        Cache::flush();
        DB::table('staff')->where('id', $this->staff('Kerry')->id)->update(['pin_hash' => Hash::make('4821')]);   // manager and chef
        DB::table('staff')->where('id', $this->staff('James')->id)->update(['pin_hash' => Hash::make('7390')]);   // server
    }

    private function sent(): PrintJob
    {
        $o = $this->signIn('James')->postJson('/api/tabs/create', ['tab_name' => 'kds', 'guest_count' => 2])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('James')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('James')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        return PrintJob::where('order_id', $o)->where('kind', 'kitchen')->firstOrFail();
    }

    public function test_bump_one_stamps_the_chef_and_the_wait_and_repeats_safely(): void
    {
        $job = $this->sent();
        $job->forceFill(['created_at' => now()->subSeconds(90)])->save();
        $r = $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertOk();
        $this->assertGreaterThanOrEqual(90, $r->json('wait_sec'));
        $job->refresh();
        $this->assertSame($this->staff('Kerry')->id, (int) $job->preparing_by);
        $this->assertSame('cooking', OrderItem::where('ticket_id', $job->id)->where('is_modifier', false)->value('status'));
        $this->assertNotNull($job->sopt_sec);                                  // the standard was frozen
        $first = $job->preparing_at;
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertOk()->assertJsonPath('repeat', true);
        $this->assertEquals($first, $job->refresh()->preparing_at);
    }

    public function test_a_wrong_code_changes_nothing_and_a_server_cannot_cook(): void
    {
        $job = $this->sent();
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '0000'])->assertStatus(401);
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '7390'])->assertStatus(403)->assertJsonPath('code', 'NOT_ALLOWED');
        $this->assertNull($job->refresh()->preparing_at);
    }

    public function test_five_wrong_tries_lock_the_screen_for_a_while(): void
    {
        $job = $this->sent();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '1111'])->assertStatus(401);
        }
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertStatus(429);
    }

    public function test_a_personal_kds_code_replaces_the_pin_and_locks_after_five_wrong_tries(): void
    {
        $job = $this->sent();
        $this->postJson('/api/station/kds/codes/own', ['pin' => '4821', 'new_code' => '55'])->assertStatus(422);
        $this->postJson('/api/station/kds/codes/own', ['pin' => '4821', 'new_code' => '246810'])->assertOk();
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertStatus(401);   // the PIN no longer works here
        $kerry = $this->staff('Kerry')->id;
        for ($i = 0; $i < 5; $i++) {
            Cache::flush();   // the screen's own limit is not what is being tested here
            $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '999999', 'staff_id' => $kerry])->assertStatus(401);
        }
        Cache::flush();                                                                                                      // the screen limit is separate from the person's lock
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '246810', 'staff_id' => $kerry])->assertStatus(423);   // locked, even with the right code
        app(\App\Services\Kds\KdsCodes::class)->reset($kerry);                                                              // what the manager's reset does
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertOk();
    }

    public function test_ready_is_classified_and_late_needs_a_reason(): void
    {
        $job = $this->sent();
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertOk();
        $job->refresh()->forceFill(['sopt_sec' => 600, 'target_sec' => 600, 'preparing_at' => now()->subSeconds(750)])->save();      // 125 percent: late
        $this->postJson("/api/station/kds/tickets/{$job->id}/ready", ['code' => '4821'])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->assertNull($job->refresh()->class_strict);
        $r = $this->postJson("/api/station/kds/tickets/{$job->id}/ready", ['code' => '4821', 'reason_code' => 'remake'])->assertOk();
        $this->assertSame('late', $r->json('class_strict'));
        $job->refresh();
        $this->assertSame('remake', $job->reason_code);
        $this->assertNotNull($job->bumped_at);
        $this->assertFalse((bool) $job->bulk_bump);
    }

    public function test_ready_on_time_needs_no_reason_and_an_unstarted_ticket_is_a_bulk_bump(): void
    {
        $job = $this->sent();
        $job->forceFill(['sopt_sec' => 600, 'target_sec' => 600])->save();
        $job->forceFill(['created_at' => now()->subSeconds(500)])->save();
        $r = $this->postJson("/api/station/kds/tickets/{$job->id}/ready", ['code' => '4821'])->assertOk();
        $this->assertSame('on_time', $r->json('class_strict'));
        $this->assertTrue((bool) $job->refresh()->bulk_bump);
        // the classification is never edited
        $kept = $job->class_strict;
        $this->postJson('/api/station/tickets/'.$job->id.'/recall', ['code' => '4821'])->assertOk();
        $job->refresh()->forceFill(['created_at' => now()->subHour()])->save();
        $this->postJson("/api/station/kds/tickets/{$job->id}/ready", ['code' => '4821'])->assertOk()->assertJsonPath('repeat', true);
        $this->assertSame($kept, $job->refresh()->class_strict);
    }

    public function test_the_standard_is_the_critical_path_not_the_sum(): void
    {
        $job = $this->sent();
        $it = Item::where('sku', 'lemon-cake')->firstOrFail();
        KdsSettings::put(['skt_sec' => 600, 'expo_buffer_sec' => 120]);
        $this->assertSame(720, app(Standards::class)->sopt($job->id)['sopt_sec']);        // 600 + 120 buffer
        app(Standards::class)->set('item', $it->id, 300, 1);
        $this->assertSame(420, app(Standards::class)->sopt($job->id)['sopt_sec']);        // 300 + 120
        $this->assertSame(1, DB::table('kds_standard_versions')->where('entity', 'item')->whereNull('valid_to')->count());
        app(Standards::class)->set('item', $it->id, 240, 1);
        $this->assertSame(2, DB::table('kds_standard_versions')->where('entity', 'item')->count());     // history kept
    }

    public function test_bands_must_stay_in_order(): void
    {
        KdsSettings::put(['bands' => ['early' => 90, 'on_time' => 80]]);
        $this->assertSame(80, KdsSettings::get()['bands']['early']);                       // refused, defaults kept
        $this->assertSame('very_late', KdsSettings::classify(140));
        $this->assertSame('very_very_late', KdsSettings::classify(151));
        $this->assertSame('early', KdsSettings::classify(79));
    }

    public function test_load_levels_and_the_hold_rule(): void
    {
        $l = app(Load::class);
        $this->assertSame('low', $l->levelFor(29));
        $this->assertSame('normal', $l->levelFor(30));
        $this->assertSame('high', $l->levelFor(61));
        $this->assertSame('extreme', $l->levelFor(86));
        $this->assertEquals(1.15, $l->multiplier('high'));
        $this->assertEquals(1.0, $l->multiplier('normal'));
        // a want for a new level starts a hold; it does not change the level in force at once
        DB::table('kds_settings')->updateOrInsert(['key' => 'load_state'], ['value' => json_encode(['level' => 'low', 'pending' => 'high', 'pending_since' => now()->subMinutes(3)->toIso8601String()])]);
        KdsSettings::put(['kli' => ['max' => ['orders' => 1, 'occupancy' => 1, 'guests' => 1, 'open_items' => 1]]]);
        $this->sent();
        $r = $l->tick();
        $this->assertSame('low', $r['level']);
        $this->assertNotNull($r['pending']);
    }

    public function test_producing_a_batch_is_open_to_a_chef_but_writing_off_needs_the_right(): void
    {
        $pid = DB::table('kds_prep_items')->insertGetId(['name' => 'Caesar salad mix', 'unit' => 'kg', 'batch_qty' => 2, 'shelf_life_sec' => 4 * 3600, 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->postJson('/api/station/kds/batches', ['code' => '4821', 'prep_item_id' => $pid, 'qty' => 2.5])->assertOk();
        $this->assertStringStartsWith('B-', $r->json('batch_no'));
        $b = DB::table('kds_batches')->first();
        $this->assertEqualsWithDelta(4, \Illuminate\Support\Carbon::parse($b->produced_at)->diffInHours(\Illuminate\Support\Carbon::parse($b->expires_at)), 0.01);
        $this->postJson('/api/station/kds/batches', ['code' => '7390', 'prep_item_id' => $pid, 'qty' => 1])->assertStatus(403);          // a server cannot cook
        // using or writing off is not a chef's right by default
        DB::table('staff_permissions')->where('permission_code', 'KDS_INVENTORY')->delete();
        DB::table('staff_permissions')->where('staff_id', $this->staff('Kerry')->id)->where('permission_code', 'KDS_MANAGE')->delete();   // the head chef's role comes from this right
        $this->postJson("/api/station/kds/batches/{$b->id}/take", ['code' => '4821', 'qty' => 1, 'type' => 'wasted'])->assertStatus(403)->assertJsonPath('code', 'NOT_ALLOWED');
        DB::table('staff_permissions')->insert(['staff_id' => $this->staff('Kerry')->id, 'permission_code' => 'KDS_INVENTORY']);
        $this->postJson("/api/station/kds/batches/{$b->id}/take", ['code' => '4821', 'qty' => 1, 'type' => 'used'])->assertOk();
        $this->postJson("/api/station/kds/batches/{$b->id}/take", ['code' => '4821', 'qty' => 9, 'type' => 'used'])->assertStatus(422);
        $this->assertEquals(1.5, (float) DB::table('kds_batches')->where('id', $b->id)->value('remaining'));
    }

    public function test_a_batch_goes_expiring_then_expired_and_the_waste_is_logged_once(): void
    {
        $pid = DB::table('kds_prep_items')->insertGetId(['name' => 'Tomato sauce', 'unit' => 'l', 'batch_qty' => 5, 'shelf_life_sec' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/station/kds/batches', ['code' => '4821', 'prep_item_id' => $pid, 'qty' => 5])->assertOk();
        $id = DB::table('kds_batches')->value('id');
        $this->assertSame(0, app(Batches::class)->sweep());
        $this->assertSame('fresh', DB::table('kds_batches')->where('id', $id)->value('status'));
        DB::table('kds_batches')->where('id', $id)->update(['expires_at' => now()->addSeconds(100)]);                  // 10 percent left: expiring
        app(Batches::class)->sweep();
        $this->assertSame('expiring', DB::table('kds_batches')->where('id', $id)->value('status'));
        DB::table('kds_batches')->where('id', $id)->update(['expires_at' => now()->subSecond()]);
        $this->assertSame(1, app(Batches::class)->sweep());
        $this->assertSame(0, app(Batches::class)->sweep());                                                              // not again
        $this->assertSame('expired', DB::table('kds_batches')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('kds_batch_movements')->where('batch_id', $id)->where('type', 'wasted')->count());
        $this->assertEquals(5.0, (float) DB::table('kds_batch_movements')->where('batch_id', $id)->where('type', 'wasted')->value('qty'));
    }

    public function test_temperature_out_of_range_raises_an_alert(): void
    {
        DB::table('staff_permissions')->updateOrInsert(['staff_id' => $this->staff('Kerry')->id, 'permission_code' => 'KDS_INVENTORY'], []);
        $sid = DB::table('kds_storages')->where('name', 'Walk-in chiller')->value('id');
        $this->postJson("/api/station/kds/storages/$sid/temperature", ['code' => '4821', 'temp_c' => 3.5])->assertOk()->assertJsonPath('in_range', true);
        $this->postJson("/api/station/kds/storages/$sid/temperature", ['code' => '4821', 'temp_c' => 9])->assertOk()->assertJsonPath('in_range', false);
        $this->assertSame(1, DB::table('kds_events')->where('type', 'alert_raised')->count());
    }

    public function test_verify_checks_a_right_without_changing_anything(): void
    {
        $this->postJson('/api/station/kds/verify', ['code' => '4821', 'perm' => 'KDS_REPORTS'])->assertOk()->assertJsonPath('by', 'Kerry');
        $this->postJson('/api/station/kds/verify', ['code' => '7390', 'perm' => 'KDS_REPORTS'])->assertStatus(403);
        $this->postJson('/api/station/kds/verify', ['code' => '0000', 'perm' => 'KDS_REPORTS'])->assertStatus(401);
    }

    public function test_settings_and_standards_need_the_manage_right(): void
    {
        $this->postJson('/api/station/kds/settings', ['code' => '7390', 'settings' => ['skt_sec' => 900]])->assertStatus(403);
        DB::table('staff_permissions')->updateOrInsert(['staff_id' => $this->staff('Kerry')->id, 'permission_code' => 'KDS_MANAGE'], []);
        $this->postJson('/api/station/kds/settings', ['code' => '4821', 'settings' => ['skt_sec' => 900]])->assertOk()->assertJsonPath('settings.skt_sec', 900);
        $this->postJson('/api/station/kds/standards', ['code' => '4821', 'entity' => 'group', 'entity_id' => 0, 'value_sec' => 5])->assertStatus(422);
    }

    public function test_the_live_board_carries_stage_and_clocks(): void
    {
        $job = $this->sent();
        $t = collect($this->getJson('/api/station/board')->assertOk()->json('tickets'))->firstWhere('id', $job->id);
        $this->assertSame('new', $t['stage']);
        $this->assertGreaterThan(0, $t['sopt_sec']);
        $this->postJson("/api/station/kds/tickets/{$job->id}/prepare", ['code' => '4821'])->assertOk();
        $t = collect($this->getJson('/api/station/board')->json('tickets'))->firstWhere('id', $job->id);
        $this->assertSame('preparing', $t['stage']);
        $this->assertSame('Kerry', $t['preparing_by']);
        $this->assertNotNull($this->getJson('/api/station/board')->json('kds.load.level'));
    }
}
