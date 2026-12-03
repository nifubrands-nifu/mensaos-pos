<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Services\Kds\Board\KitchenReports;
use App\Services\Kds\KdsCodes;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;

/** The eight detailed kitchen reports, and head chef / chef coming from the Back Office rights. */
class KitchenReportsTest extends PosApiTestCase
{
    public function test_every_kitchen_report_runs_and_reads_the_recorded_kitchen_activity(): void
    {
        $chef = Staff::first();
        $now = now();
        foreach ([[300, 600, 'on_time'], [200, 1200, 'late'], [100, 500, 'early']] as $i => [$wait, $prep, $cls]) {
            DB::table('kds_events')->insert(['type' => 'ticket.ready', 'staff_id' => $chef->id, 'payload' => json_encode(['order_id' => 10 + $i, 'station' => 'Grill', 'wait_sec' => $wait, 'prep_sec' => $prep, 'sopt_sec' => 600, 'class_strict' => $cls, 'load_level' => 'normal', 'preparing_by' => $chef->id]), 'created_at' => $now]);
        }
        DB::table('kds_shifts')->insert(['started_by' => $chef->id, 'started_at' => $now->copy()->subHours(5), 'ended_by' => $chef->id, 'ended_at' => $now->copy()->subHour(), 'created_at' => $now, 'updated_at' => $now]);
        $item = DB::table('kds_prep_items')->insertGetId(['name' => 'Tomato sauce', 'unit' => 'kg', 'batch_qty' => 5, 'shelf_life_sec' => 3600, 'created_at' => $now, 'updated_at' => $now]);
        $bid = DB::table('kds_batches')->insertGetId(['batch_no' => 'B-T-001', 'prep_item_id' => $item, 'name' => 'Tomato sauce', 'qty' => 5, 'remaining' => 1, 'unit' => 'kg', 'produced_at' => $now->copy()->subHours(2), 'shelf_life_sec' => 3600, 'expires_at' => $now->copy()->addHour(),
            'chef_id' => $chef->id, 'status' => 'fresh', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('kds_batch_movements')->insert(['batch_id' => $bid, 'type' => 'wasted', 'qty' => 1, 'reason' => 'spoiled', 'staff_id' => $chef->id, 'created_at' => $now]);

        $kr = app(KitchenReports::class);
        $r = $kr->run('prep_times', null, null);
        $this->assertCount(3, $r['rows']);
        $this->assertSame('Grill', $r['rows'][0]['station']);
        $this->assertSame('67%', collect($r['tiles'])->firstWhere('label', 'On time')['value']);
        $this->assertSame(3, $kr->run('prep_by_chef', null, null)['rows'][0]['tickets']);
        $this->assertSame(3, $kr->run('efficiency', null, null)['rows'][0]['tickets']);
        $this->assertCount(1, $kr->run('shift', null, null)['rows']);
        $this->assertSame('Tomato sauce', $kr->run('production', null, null)['rows'][0]['item']);
        $this->assertSame('spoiled', $kr->run('writeoffs', null, null)['rows'][0]['reason']);
        $this->assertSame('spoiled', $kr->run('wastage', null, null)['rows'][0]['reason']);
        $this->assertSame('B-T-001', $kr->run('batch', null, null)['rows'][0]['batch_no']);
    }

    public function test_bad_reports_and_ranges_are_refused(): void
    {
        $kr = app(KitchenReports::class);
        $this->expectException(ApiException::class);
        $kr->run('nope', null, null);
    }

    public function test_a_range_over_92_days_is_refused(): void
    {
        $this->expectException(ApiException::class);
        app(KitchenReports::class)->run('shift', now()->subDays(200)->toDateString(), now()->toDateString());
    }

    public function test_head_chef_and_chef_follow_the_back_office_rights(): void
    {
        $s = Staff::first();
        DB::table('permissions')->updateOrInsert(['code' => 'KITCHEN_COOK'], ['label' => 'x']);
        DB::table('permissions')->updateOrInsert(['code' => 'KDS_MANAGE'], ['label' => 'x']);
        DB::table('staff_permissions')->where('staff_id', $s->id)->whereIn('permission_code', ['KDS_MANAGE', 'KITCHEN_COOK'])->delete();
        DB::table('staff_permissions')->insert(['staff_id' => $s->id, 'permission_code' => 'KITCHEN_COOK']);
        $this->assertSame('chef', KdsCodes::roleFromRights($s->fresh()));
        DB::table('staff_permissions')->insert(['staff_id' => $s->id, 'permission_code' => 'KDS_MANAGE']);
        $this->assertSame('head', KdsCodes::roleFromRights($s->fresh()));
    }
}
