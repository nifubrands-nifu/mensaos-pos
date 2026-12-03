<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\PrintJob;
use App\Services\Hub\Pairing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** The /kds screen: what it reads (inventory board, orders, reports behind a code) and how it is served and paired. */
class KdsBoardTest extends PosApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('kds_shifts')->insert(['started_by' => 1, 'started_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);   // the kitchen shift is open
        Cache::flush();
        DB::table('staff')->where('id', $this->staff('Kerry')->id)->update(['pin_hash' => Hash::make('4821')]);
        DB::table('staff')->where('id', $this->staff('James')->id)->update(['pin_hash' => Hash::make('7390')]);
    }

    private function batch(string $name, int $madeMinAgo, int $lifeMin, float $qty = 4): int
    {
        $made = now()->subMinutes($madeMinAgo);
        $pid = DB::table('kds_prep_items')->where('name', $name)->value('id') ?? DB::table('kds_prep_items')->insertGetId(['name' => $name, 'unit' => 'kg', 'batch_qty' => $qty, 'shelf_life_sec' => $lifeMin * 60, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('kds_batches')->insertGetId(['batch_no' => 'B-'.str_replace(' ', '', $name), 'prep_item_id' => $pid, 'name' => $name, 'qty' => $qty, 'remaining' => $qty, 'unit' => 'kg', 'produced_at' => $made, 'shelf_life_sec' => $lifeMin * 60,
            'expires_at' => $made->copy()->addMinutes($lifeMin), 'chef_id' => $this->staff('Kerry')->id, 'status' => 'fresh', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_screen_is_a_static_app_under_kds_like_the_waiter_app(): void
    {
        foreach (['index.html', 'app.js', 'kds.css', 'sw.js', 'manifest.webmanifest', 'icon-192.png'] as $f) {
            $this->assertFileExists(public_path('kds/'.$f));
        }
        $m = json_decode(file_get_contents(public_path('kds/manifest.webmanifest')), true);
        $this->assertSame('/kds/', $m['scope']);
        $this->assertStringContainsString('/assets/js/csrf.js', file_get_contents(public_path('kds/index.html')));      // device token and CSRF, as on every till page
    }

    public function test_a_kitchen_screen_is_paired_like_a_waiter_phone(): void
    {
        $this->assertContains('kitchen', Pairing::KINDS);
        $code = Pairing::newCode('kitchen', null);
        $this->assertNotEmpty($code);
        $this->assertStringContainsString("kitchen: '/kds/'", file_get_contents(resource_path('pages/pair.html')));
    }

    public function test_the_inventory_board_shows_shelf_life_and_status(): void
    {
        $this->batch('Caesar mix', 60, 360);          // 83% left: fresh
        $this->batch('Garden mix', 250, 300);         // 17% left: expiring
        $this->batch('Rice', 300, 240, 6);            // past its life: expired even before the sweep runs
        $r = $this->getJson('/api/station/kds/data/inventory')->assertOk();
        $by = collect($r->json('batches'))->keyBy('name');
        $this->assertSame('fresh', $by['Caesar mix']['status']);
        $this->assertSame('expiring', $by['Garden mix']['status']);
        $this->assertSame('expired', $by['Rice']['status']);
        $this->assertGreaterThan(70, $by['Caesar mix']['life_left_pct']);
        $this->assertSame(1, $r->json('kpis.fresh'));
        $this->assertSame(1, $r->json('kpis.expiring'));
        $this->assertNotEmpty($r->json('storages'));
    }

    public function test_movements_and_waste_by_reason_are_listed(): void
    {
        $id = $this->batch('Sauce', 30, 600);
        DB::table('kds_batch_movements')->insert([['batch_id' => $id, 'type' => 'produced', 'qty' => 4, 'reason' => null, 'created_at' => now()], ['batch_id' => $id, 'type' => 'wasted', 'qty' => 1.5, 'reason' => 'overproduction', 'created_at' => now()]]);
        $r = $this->getJson('/api/station/kds/data/inventory')->assertOk();
        $this->assertCount(2, $r->json('movements'));
        $this->assertSame('overproduction', $r->json('flows.waste_by_reason.0.reason'));
        $this->assertEquals(1.5, $r->json('kpis.waste_today'));
    }

    public function test_the_live_screen_gets_tickets_and_the_side_panels_in_one_call(): void
    {
        $o = $this->signIn('James')->postJson('/api/tabs/create', ['tab_name' => 'kds', 'guest_count' => 2])->assertOk()->json('order_id');
        $this->signIn('James')->postJson("/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('James')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $r = $this->getJson('/api/station/kds/data/live')->assertOk();
        $this->assertNotEmpty($r->json('board.tickets'));
        $this->assertSame('new', $r->json('board.tickets.0.stage'));
        $this->assertNotNull($r->json('board.kds.load.level'));
        $this->assertArrayHasKey('heat', $r->json('panels'));
        $this->assertArrayHasKey('stations', $r->json('panels'));
        $this->assertArrayHasKey('reservations', $r->json('panels'));
    }

    public function test_reports_stay_locked_until_a_code_with_the_right(): void
    {
        $this->getJson('/api/station/kds/data/reports')->assertStatus(403)->assertJsonPath('code', 'LOCKED');
        $this->postJson('/api/station/kds/data/unlock', ['code' => '7390'])->assertStatus(403)->assertJsonPath('code', 'NOT_ALLOWED');      // a server has no reports right
        $this->postJson('/api/station/kds/data/unlock', ['code' => '0000'])->assertStatus(401);
        $tok = $this->postJson('/api/station/kds/data/unlock', ['code' => '4821'])->assertOk()->json('token');
        $this->getJson('/api/station/kds/data/reports', ['X-Unlock' => $tok])->assertOk()->assertJsonPath('by', 'Kerry')->assertJsonStructure(['by_hour', 'class_mix', 'chefs', 'waste']);
        $this->getJson('/api/station/kds/data/reports', ['X-Unlock' => 'forged'])->assertStatus(403);
    }

    public function test_chef_metrics_need_a_minimum_sample_and_carry_load_context(): void
    {
        $kerry = $this->staff('Kerry')->id;
        for ($i = 0; $i < 12; $i++) {
            DB::table('kds_events')->insert(['type' => 'ticket.ready', 'staff_id' => $kerry, 'created_at' => now()->subMinutes($i * 5), 'payload' => json_encode(['prep_sec' => 600, 'sopt_sec' => 600, 'wait_sec' => 60, 'class_strict' => 'on_time', 'load_level' => $i < 3 ? 'high' : 'normal'])]);
        }
        DB::table('kds_events')->insert(['type' => 'ticket.ready', 'staff_id' => $this->staff('James')->id, 'created_at' => now(), 'payload' => json_encode(['prep_sec' => 100, 'sopt_sec' => 600, 'class_strict' => 'early'])]);
        $tok = $this->postJson('/api/station/kds/data/unlock', ['code' => '4821'])->json('token');
        $r = $this->getJson('/api/station/kds/data/reports', ['X-Unlock' => $tok])->assertOk();
        $this->assertCount(1, $r->json('chefs'));                                  // one ticket says nothing about a person
        $this->assertSame('Kerry', $r->json('chefs.0.chef'));
        $this->assertSame(100, $r->json('chefs.0.avg_ratio_pct'));
        $this->assertSame(25, $r->json('chefs.0.busy_share_pct'));                 // 3 of 12 in busy service
    }

    public function test_orders_show_stage_and_the_three_durations(): void
    {
        $o = $this->signIn('James')->postJson('/api/tabs/create', ['tab_name' => 'Bar tab', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->signIn('James')->postJson("/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('James')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $job = PrintJob::where('order_id', $o)->where('kind', 'kitchen')->firstOrFail();
        $job->forceFill(['created_at' => now()->subMinutes(20), 'bumped_at' => now(), 'preparing_at' => now()->subMinutes(18), 'preparing_by' => $this->staff('Kerry')->id, 'ready_by' => $this->staff('Kerry')->id,
            'wait_sec' => 120, 'prep_sec' => 900, 'sopt_sec' => 840, 'class_strict' => 'late', 'reason_code' => 'remake', 'load_level' => 'high'])->save();
        $row = collect($this->getJson('/api/station/kds/data/orders')->assertOk()->json('rows'))->firstWhere('id', $job->id);
        $this->assertSame('ready', $row['stage']);
        $this->assertSame(1020, $row['total_sec']);
        $this->assertSame('Kerry', $row['took']);
        $this->assertSame('late', $row['class']);
    }

    public function test_the_open_screen_can_be_switched_off(): void
    {
        config(['pos.kitchen.open_station' => false]);
        $this->getJson('/api/station/kds/data/inventory')->assertStatus(403)->assertJsonPath('code', 'STATION_CLOSED');
    }
}
