<?php

namespace Tests\Feature;

use App\Models\FloorLayout;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\RestaurantTable;
use App\Models\Section;
use Illuminate\Support\Facades\DB;

class FloorLayoutTest extends PosApiTestCase
{
    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    public function test_dragged_tables_are_saved_together_and_audited(): void
    {
        $a = RestaurantTable::orderBy('id')->first();
        $b = RestaurantTable::orderBy('id')->skip(1)->first();
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $a->id, 'x' => 12.5, 'y' => 80], ['id' => $b->id, 'x' => 90, 'y' => 5]]])->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame([12.5, 80.0], [(float) $a->refresh()->pos_x, (float) $a->pos_y]);
        $this->assertSame([90.0, 5.0], [(float) $b->refresh()->pos_x, (float) $b->pos_y]);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'floor_layout_changed']);
    }

    public function test_one_bad_table_in_the_save_changes_nothing(): void
    {
        $a = RestaurantTable::orderBy('id')->first();
        $before = [(float) $a->pos_x, (float) $a->pos_y];
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $a->id, 'x' => 40, 'y' => 40], ['id' => 999999, 'x' => 1]]])->assertStatus(404);
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $a->id, 'x' => 140]]])->assertStatus(422);
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $a->id, 'y' => -5]]])->assertStatus(422);
        $this->assertSame($before, [(float) $a->refresh()->pos_x, (float) $a->pos_y]);
    }

    public function test_sections_and_tables_can_only_be_set_up_in_the_back_office(): void
    {
        $s = Section::firstOrFail();
        $t = RestaurantTable::orderBy('id')->first();
        $this->h_call('POST', '/api/floor/layout/tables', ['section_id' => $s->id, 'label' => 'NEW1', 'seats' => 4, 'shape' => 'square'])->assertStatus(403)->assertJsonPath('code', 'MANAGED_BY_BACK_OFFICE');
        $this->h_call('POST', '/api/floor/layout/sections', ['name' => 'Rooftop'])->assertStatus(403)->assertJsonPath('code', 'MANAGED_BY_BACK_OFFICE');
        $this->h_call('DELETE', "/api/floor/layout/tables/{$t->id}")->assertStatus(403)->assertJsonPath('code', 'MANAGED_BY_BACK_OFFICE');
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $t->id, 'label' => 'ZZ1']]])->assertStatus(403)->assertJsonPath('code', 'MANAGED_BY_BACK_OFFICE');
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $t->id, 'x' => 33, 'y' => 44]]])->assertOk();   // moving a table on the floor is still allowed
        $this->assertEquals(33, (float) $t->refresh()->pos_x);
    }

    public function test_layout_setups_save_and_restore_positions(): void
    {
        $a = RestaurantTable::orderBy('id')->first();
        [$x0, $y0] = [(float) $a->pos_x, (float) $a->pos_y];
        $this->h_call('POST', '/api/floor/layout/setups', ['name' => 'Lunch'])->assertStatus(201)->assertJsonPath('layouts.0.current', true);
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $a->id, 'x' => 3, 'y' => 4]]])->assertOk()->assertJsonPath('layouts.0.current', false);   // no longer matches a setup
        $this->h_call('POST', '/api/floor/layout/setups', ['name' => 'Wedding'])->assertStatus(201);
        $lunch = FloorLayout::where('name', 'Lunch')->firstOrFail();
        $this->h_call('POST', "/api/floor/layout/setups/{$lunch->id}/apply")->assertOk()->assertJsonPath('moved', RestaurantTable::count());
        $this->assertSame([$x0, $y0], [(float) $a->refresh()->pos_x, (float) $a->pos_y]);
        $this->assertSame(1, FloorLayout::where('is_current', true)->count());
        $this->h_call('POST', '/api/floor/layout/setups', ['name' => 'Lunch'])->assertStatus(201);       // same name replaces, not duplicates
        $this->assertSame(1, FloorLayout::where('name', 'Lunch')->count());
        $this->h_call('DELETE', "/api/floor/layout/setups/{$lunch->id}")->assertOk();
        $this->assertNull(FloorLayout::find($lunch->id));
    }

    public function test_a_table_made_after_a_setup_stays_where_it_is_when_the_setup_is_used(): void
    {
        $this->h_call('POST', '/api/floor/layout/setups', ['name' => 'Base'])->assertStatus(201);
        $s = Section::firstOrFail();
        RestaurantTable::create(['section_id' => $s->id, 'label' => 'LATE1', 'seats' => 2, 'shape' => 'square', 'pos_x' => 77, 'pos_y' => 66]);   // tables arrive from the back office, not from the till
        $this->h_call('POST', '/api/floor/layout/setups/'.FloorLayout::where('name', 'Base')->value('id').'/apply')->assertOk();
        $this->assertSame([77.0, 66.0], [(float) RestaurantTable::where('label', 'LATE1')->value('pos_x'), (float) RestaurantTable::where('label', 'LATE1')->value('pos_y')]);
    }

    public function test_only_people_with_the_layout_permission_may_edit_the_floor(): void
    {
        $this->h_call('GET', '/api/floor/layout', [], 'James')->assertStatus(403);
        $a = RestaurantTable::orderBy('id')->first();
        $this->h_call('PUT', '/api/floor/layout/tables', ['tables' => [['id' => $a->id, 'x' => 1]]], 'James')->assertStatus(403);
        $this->h_call('GET', '/api/floor/layout', [], 'Kerry')->assertOk()->assertJsonStructure(['sections' => [['id', 'name', 'tables']], 'layouts']);
    }

}
