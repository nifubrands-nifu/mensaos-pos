<?php

namespace Tests\Feature;

use App\Models\RestaurantTable;
use App\Models\Section;
use App\Services\Sync\ConfigApplier;
use App\Services\Sync\FloorNumbering;
use App\Services\Sync\SyncConfig;

class FloorNumberingTest extends PosApiTestCase
{
    private function row(string $code, string $name, array $d, bool $active = true): array
    {
        return ['code' => $code, 'name' => $name, 'data' => $d, 'site_ids' => [], 'is_active' => $active, 'effective_from' => null, 'effective_to' => null];
    }

    public function test_labels_are_prefix_plus_padded_number(): void
    {
        $this->assertSame(['T01', 'T02', 'T03'], FloorNumbering::labels(['table_prefix' => 'T', 'first_number' => 1, 'table_count' => 3, 'number_width' => 2]));
        $this->assertSame(['10', '11'], FloorNumbering::labels(['table_prefix' => '', 'first_number' => 10, 'table_count' => 2]));
        $this->assertCount(200, FloorNumbering::labels(['table_prefix' => 'X', 'first_number' => 1, 'table_count' => 5000]));
    }

    public function test_package_creates_section_and_tables_and_reapplying_changes_nothing(): void
    {
        $pkg = ['entities' => ['floor_section' => [$this->row('FLR-0001', 'Terrace', ['table_prefix' => 'TR', 'first_number' => 1, 'table_count' => 4, 'seats' => 4, 'shape' => 'circle', 'number_width' => 0, 'flag_minutes' => 30])]]];
        (new ConfigApplier)->apply($pkg);
        $s = Section::where('external_code', 'FLR-0001')->firstOrFail();
        $this->assertSame(['TR1', 'TR2', 'TR3', 'TR4'], RestaurantTable::where('section_id', $s->id)->orderBy('id')->pluck('label')->all());
        $this->assertSame(30, (int) $s->flag_minutes);
        $before = [Section::count(), RestaurantTable::count()];
        (new ConfigApplier)->apply($pkg);
        $this->assertSame($before, [Section::count(), RestaurantTable::count()]);
    }

    public function test_growing_the_run_adds_tables_and_shrinking_it_keeps_them_with_a_warning(): void
    {
        $mk = fn (int $n) => ['entities' => ['floor_section' => [$this->row('FLR-0002', 'Bar', ['table_prefix' => 'B', 'first_number' => 1, 'table_count' => $n, 'seats' => 2, 'shape' => 'square'])]]];
        (new ConfigApplier)->apply($mk(2));
        (new ConfigApplier)->apply($mk(4));
        $this->assertSame(4, RestaurantTable::where('label', 'like', 'B%')->count());
        // the Back Office owns the tables: ones that leave the run go, unless they have order history (then they stay with a warning)
        $b4 = RestaurantTable::where('label', 'B4')->firstOrFail();
        \Illuminate\Support\Facades\DB::table('order_tables')->insert(['order_id' => \App\Models\Order::create(['order_type' => 'table', 'table_id' => $b4->id, 'waiter_id' => \App\Models\Staff::value('id'), 'status' => 'closed'])->id, 'table_id' => $b4->id, 'is_primary' => true, 'active_key' => null]);
        $w = (new ConfigApplier)->apply($mk(1));
        $this->assertSame(['B1', 'B4'], RestaurantTable::where('label', 'like', 'B%')->orderBy('label')->pluck('label')->all());
        $this->assertNotEmpty(array_filter($w, fn ($x) => str_contains($x, 'outside the numbering run')));
    }

    public function test_a_label_used_in_another_section_is_not_duplicated(): void
    {
        $other = Section::create(['name' => 'Garden', 'sort_order' => 90]);
        RestaurantTable::create(['section_id' => $other->id, 'label' => 'Z1', 'seats' => 2]);
        $w = (new ConfigApplier)->apply(['entities' => ['floor_section' => [$this->row('FLR-0003', 'Zone', ['table_prefix' => 'Z', 'first_number' => 1, 'table_count' => 2])]]]);
        $this->assertSame(1, RestaurantTable::where('label', 'Z1')->count());
        $this->assertSame(1, RestaurantTable::where('label', 'Z2')->count());
        $this->assertNotEmpty(array_filter($w, fn ($x) => str_contains($x, 'already exists in another section')));
    }

    public function test_login_feed_carries_only_a_valid_small_image_logo(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgo=';
        $set = fn ($img) => $this->setPackage(['entities' => ['branding' => [$this->row('POS_LOGIN', 'POS login logo', ['image' => $img])]]]);
        $set($png);
        $this->assertSame($png, SyncConfig::logo());
        $set('data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=');
        $this->assertNull(SyncConfig::logo());
        $set('javascript:alert(1)');
        $this->assertNull(SyncConfig::logo());
    }

    private function setPackage(array $pkg): void
    {
        \App\Services\Sync\SyncState::put('package', $pkg);
        SyncConfig::forget();
    }
}
