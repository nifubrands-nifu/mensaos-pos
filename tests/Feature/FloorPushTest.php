<?php

namespace Tests\Feature;

use App\Models\RestaurantTable;
use App\Models\Section;
use App\Services\Sync\SyncService;
use Illuminate\Support\Facades\Http;

/** The till sends its floor plan to the Back Office so online booking shows the same layout. */
class FloorPushTest extends PosApiTestCase
{
    public function test_the_floor_plan_is_sent_once_until_it_changes(): void
    {
        config(['pos.sync.url' => 'https://bo.example.com', 'pos.sync.token' => 'tok']);
        Http::fake(['*' => Http::response(['ok' => true, 'tables' => 1], 200)]);
        $s = Section::create(['name' => 'Terrace', 'sort_order' => 1, 'external_code' => 'FLR-1']);
        $t = RestaurantTable::create(['section_id' => $s->id, 'label' => 'T01', 'shape' => 'circle', 'pos_x' => 33, 'pos_y' => 60, 'seats' => 4]);
        $svc = app(SyncService::class);
        $svc->pushFloor();
        Http::assertSent(function ($r) {
            $mine = collect($r['sections'] ?? [])->firstWhere('code', 'FLR-1');   // the demo data has its own sections too

            return str_ends_with($r->url(), '/api/v1/sync/floor') && $mine && $mine['tables'][0]['x'] == 33.0 && $mine['tables'][0]['label'] === 'T01';
        });
        $svc->pushFloor();   // unchanged: not sent again
        Http::assertSentCount(1);
        $t->update(['pos_x' => 50]);
        $svc->pushFloor();
        Http::assertSentCount(2);
    }
}
