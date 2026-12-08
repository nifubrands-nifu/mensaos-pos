<?php

namespace Tests\Feature;

use App\Models\RestaurantTable;
use App\Models\Staff;
use App\Services\Sync\SyncConfig;
use App\Services\Sync\SyncState;

class TableAssignmentsTest extends PosApiTestCase
{
    private function setting(bool $on): void
    {
        $row = ['code' => 'SVC', 'name' => 'Service', 'data' => ['assign_tables' => $on], 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['service_setting' => [$row]]]);
        SyncConfig::forget();
    }

    private function ids($resp): array
    {
        return collect($resp->json('sections'))->flatMap(fn ($s) => collect($s['tables'])->pluck('id'))->all();
    }

    public function test_off_by_default_everyone_sees_every_table(): void
    {
        $all = $this->ids($this->signIn('Kerry')->getJson('/api/tables/floorplan')->assertOk());
        $this->assertSame($all, $this->ids($this->signIn('James')->getJson('/api/tables/floorplan')->assertOk()));
    }

    public function test_when_on_a_waiter_sees_and_opens_only_assigned_tables_and_managers_see_all(): void
    {
        $this->setting(true);
        $t = RestaurantTable::orderBy('id')->get();
        $james = Staff::where('name', 'James')->firstOrFail();

        $empty = $this->signIn('James')->getJson('/api/tables/floorplan')->assertOk();
        $this->assertSame([], $this->ids($empty));
        $this->assertTrue($empty->json('nothing_assigned'));

        // a server may not assign
        $this->signIn('James')->withHeaders(['Idempotency-Key' => 'a1'])->putJson("/api/table-assignments/{$james->id}", ['table_ids' => [$t[0]->id]])->assertStatus(403);

        // a manager gives James one table and one whole section
        $sec = $t->firstWhere('id', $t[3]->id)->section_id;
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => 'a2'])->putJson("/api/table-assignments/{$james->id}", ['table_ids' => [$t[0]->id], 'section_ids' => [$sec]])->assertOk();
        $mine = $this->ids($this->signIn('James')->getJson('/api/tables/floorplan')->assertOk());
        $this->assertContains($t[0]->id, $mine);
        $this->assertContains($t[3]->id, $mine);
        $this->assertCount(RestaurantTable::where('section_id', $sec)->count() + ($t[0]->section_id === $sec ? 0 : 1), $mine);

        $foreign = RestaurantTable::whereNotIn('id', $mine)->first();
        $this->assertNotNull($foreign);
        $this->signIn('James')->withHeaders(['Idempotency-Key' => 'o1'])->postJson('/api/orders/open', ['table_id' => $foreign->id, 'guest_count' => 2])->assertStatus(403)->assertJsonPath('code', 'TABLE_NOT_ASSIGNED');
        $this->signIn('James')->withHeaders(['Idempotency-Key' => 'o2'])->postJson('/api/orders/open', ['table_id' => $t[0]->id, 'guest_count' => 2])->assertOk();

        $this->signIn('James')->withHeaders(['Idempotency-Key' => 'tab1'])->postJson('/api/tabs/create', ['tab_name' => 'Bar tab', 'guest_count' => 1])->assertOk();   // tabs stay open to every waiter

        $this->assertGreaterThan(count($mine), count($this->ids($this->signIn('Kerry')->getJson('/api/tables/floorplan')->assertOk())));
    }
}
