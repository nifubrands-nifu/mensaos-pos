<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Catalog\ProductionPlace;
use App\Models\Device;
use App\Models\Order;
use App\Models\PrintJob;
use App\Services\Devices\PrinterRouting;
use App\Services\Kitchen\KitchenService;
use App\Services\Sync\ConfigApplier;

/** Production places: one ticket per place, printers per place with duplicate and backup, stations with adjacent tickets. Written but never executed in the build environment. */
class ProductionPlaceRoutingTest extends PosApiTestCase
{
    private function twoPlaceOrder(): array
    {
        $kitchen = ProductionPlace::create(['code' => 'hot-kitchen', 'name' => 'Hot kitchen', 'kds_station' => true]);
        $bar = ProductionPlace::create(['code' => 'bar', 'name' => 'Bar', 'kds_station' => true]);
        [$a, $b] = Item::where('is_active', true)->orderBy('id')->limit(2)->get()->all();
        $a->update(['production_place_id' => $kitchen->id]);
        $b->update(['production_place_id' => $bar->id]);
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        foreach ([$a, $b] as $i) {
            $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $i->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        }
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        return [$o, $kitchen, $bar];
    }

    public function test_an_order_with_two_places_gets_one_ticket_per_place(): void
    {
        [$o, $kitchen, $bar] = $this->twoPlaceOrder();
        $jobs = PrintJob::where('order_id', $o)->where('kind', 'kitchen')->get();
        $this->assertSame(2, $jobs->count());
        $this->assertEqualsCanonicalizing([$kitchen->id, $bar->id], $jobs->map(fn ($j) => $j->payload['place_id'])->all());
        foreach ($jobs as $j) {
            $this->assertCount(1, $j->payload['lines']);
        }
    }

    public function test_a_station_sees_only_its_place_and_the_adjacent_ticket_of_the_order(): void
    {
        [$o, $kitchen, $bar] = $this->twoPlaceOrder();
        $board = app(KitchenService::class)->board($bar->id);
        $this->assertCount(1, $board['tickets']);
        $t = $board['tickets'][0];
        $this->assertSame($bar->id, $t['place_id']);
        $this->assertCount(1, $t['adjacent']);
        $this->assertSame($kitchen->id, $t['adjacent'][0]['place_id']);
        $this->assertSame('waiting', $t['adjacent'][0]['state']);
        $this->assertCount(2, app(KitchenService::class)->board()['tickets']);
        $this->assertSame(['bar', 'hot-kitchen'], collect($board['places'])->pluck('code')->all());   // by name
    }

    public function test_bumping_one_place_leaves_the_other_open(): void
    {
        [$o, $kitchen, $bar] = $this->twoPlaceOrder();
        $svc = app(KitchenService::class);
        $svc->bumpOrder(\App\Models\Staff::where('name', 'Kerry')->firstOrFail(), $o, null, $bar->id);
        $open = PrintJob::where('order_id', $o)->where('kind', 'kitchen')->whereNull('bumped_at')->get();
        $this->assertCount(1, $open);
        $this->assertSame($kitchen->id, $open[0]->payload['place_id']);
    }

    public function test_routing_falls_back_place_then_default_and_keeps_duplicates_and_backup(): void
    {
        $place = ProductionPlace::create(['code' => 'bar', 'name' => 'Bar']);
        $main = Device::create(['name' => 'Bar printer', 'type' => 'printer', 'driver' => 'generic']);
        $copy = Device::create(['name' => 'Bar copy', 'type' => 'printer', 'driver' => 'generic']);
        $spare = Device::create(['name' => 'Bar spare', 'type' => 'printer', 'driver' => 'generic']);
        PrinterRouting::save('place:'.$place->id, $main->id, [$copy->id, $main->id], $spare->id);
        $job = new PrintJob(['kind' => 'kitchen', 'payload' => ['place_id' => $place->id]]);
        $r = app(PrinterRouting::class)->forJob($job, 'kitchen_printer');
        $this->assertSame($main->id, $r['main']->id);
        $this->assertSame([$copy->id], array_map(fn ($d) => $d->id, $r['duplicates']));
        $this->assertSame($spare->id, $r['backup']->id);
        // an item with no place uses the default kitchen target
        $this->assertNull(app(PrinterRouting::class)->forJob(new PrintJob(['kind' => 'kitchen', 'payload' => []]), 'kitchen_printer')['main']);
    }

    public function test_the_back_office_places_and_item_links_are_applied(): void
    {
        app(ConfigApplier::class)->apply(['entities' => [
            'production_place' => [['code' => 'PP-0001', 'name' => 'Barista', 'is_active' => true, 'data' => ['kds_station' => true, 'capacity' => 3]]],
            'category' => [], 'item' => [['code' => 'cap-1', 'name' => 'Cappuccino', 'is_active' => true, 'data' => ['production_place' => 'PP-0001']]],
        ]]);
        $p = ProductionPlace::where('external_code', 'PP-0001')->firstOrFail();
        $this->assertTrue($p->kds_station);
        $this->assertSame(3, (int) $p->capacity);
        $this->assertSame($p->id, Item::where('external_code', 'cap-1')->firstOrFail()->production_place_id);
    }

    public function test_an_option_made_at_its_own_place_goes_on_that_places_ticket_and_is_bumped_there(): void
    {
        $kitchen = ProductionPlace::create(['code' => 'hot-kitchen', 'name' => 'Hot kitchen', 'kds_station' => true]);
        $bar = ProductionPlace::create(['code' => 'bar', 'name' => 'Bar', 'kds_station' => true]);
        $g = \App\Models\Catalog\ModifierGroup::create(['code' => 'shots', 'title' => 'Shots', 'min_select' => 0, 'cook_together' => false, 'cooking_type' => 'Bar', 'production_place_id' => $bar->id]);
        $opt = \App\Models\Catalog\ModifierOption::create(['modifier_group_id' => $g->id, 'name' => 'Espresso shot', 'price_delta' => 1, 'position' => 0]);
        $item = Item::where('is_active', true)->orderBy('id')->firstOrFail();
        $item->update(['production_place_id' => $kitchen->id]);
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $item->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $line = \App\Models\OrderItem::where('order_id', $o)->where('is_modifier', false)->firstOrFail();
        $mod = \App\Models\OrderItem::create(['order_id' => $o, 'parent_id' => $line->id, 'name' => 'Espresso shot', 'qty' => 1, 'default_qty' => 0, 'half' => 0, 'unit_price' => 1, 'is_modifier' => true, 'option_id' => $opt->id, 'status' => 'new']);
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $jobs = PrintJob::where('order_id', $o)->where('kind', 'kitchen')->get()->keyBy(fn ($j) => $j->payload['place_id']);
        $this->assertCount(2, $jobs, 'one ticket at the kitchen for the item, one at the bar for the option');
        $this->assertSame([$item->name], collect($jobs[$kitchen->id]->payload['lines'])->pluck('name')->all());
        $this->assertSame('Espresso shot', $jobs[$bar->id]->payload['lines'][0]['name']);
        $this->assertSame($item->name, $jobs[$bar->id]->payload['lines'][0]['separate_for']);
        $this->assertSame($jobs[$bar->id]->id, (int) $mod->fresh()->ticket_id, 'the option is bumped at the bar');
        $this->assertSame($jobs[$kitchen->id]->id, (int) $line->fresh()->ticket_id);
    }
    public function test_one_option_with_its_own_place_goes_to_that_place_even_when_its_group_is_made_with_the_item(): void
    {
        $kitchen = ProductionPlace::create(['code' => 'hot-kitchen', 'name' => 'Hot kitchen', 'kds_station' => true]);
        $bar = ProductionPlace::create(['code' => 'bar', 'name' => 'Bar', 'kds_station' => true]);
        $g = \App\Models\Catalog\ModifierGroup::create(['code' => 'pairing', 'title' => 'Drink pairing', 'min_select' => 0, 'cook_together' => true]);
        $beer = \App\Models\Catalog\ModifierOption::create(['modifier_group_id' => $g->id, 'name' => 'Craft ale', 'price_delta' => 4, 'position' => 0, 'production_place_id' => $bar->id]);
        $side = \App\Models\Catalog\ModifierOption::create(['modifier_group_id' => $g->id, 'name' => 'Extra sauce', 'price_delta' => 1, 'position' => 1]);
        $item = Item::where('is_active', true)->orderBy('id')->firstOrFail();
        $item->update(['production_place_id' => $kitchen->id]);
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $item->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $line = \App\Models\OrderItem::where('order_id', $o)->where('is_modifier', false)->firstOrFail();
        foreach ([$beer, $side] as $opt) {
            \App\Models\OrderItem::create(['order_id' => $o, 'parent_id' => $line->id, 'name' => $opt->name, 'qty' => 1, 'default_qty' => 0, 'half' => 0, 'unit_price' => 1, 'is_modifier' => true, 'option_id' => $opt->id, 'status' => 'new']);
        }
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $jobs = PrintJob::where('order_id', $o)->where('kind', 'kitchen')->get()->keyBy(fn ($j) => $j->payload['place_id']);
        $this->assertSame('Craft ale', $jobs[$bar->id]->payload['lines'][0]['name'], 'the ale is made at the bar');
        $this->assertCount(1, $jobs[$bar->id]->payload['lines']);
        $this->assertStringContainsString('Extra sauce', json_encode($jobs[$kitchen->id]->payload['lines']), 'the sauce stays with the item');
    }
}
