<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Catalog\ProductionPlace;
use App\Models\Order;

/** Phase 17b: items belong to a production place and item reports can group by it. */
class ProductionPlaceTest extends PosApiTestCase
{
    public function test_named_finds_or_creates_and_blank_is_none(): void
    {
        $a = ProductionPlace::named('Pastry Kitchen');
        $b = ProductionPlace::named('Pastry Kitchen');
        $this->assertSame($a->id, $b->id);
        $this->assertSame('pastry-kitchen', $a->code);
        $this->assertNull(ProductionPlace::named('  '));
        $this->assertSame(1, ProductionPlace::count());
    }

    public function test_item_sales_and_consumption_group_by_production_place(): void
    {
        $item = Item::where('sku', 'lemon-cake')->firstOrFail();
        $item->update(['production_place_id' => ProductionPlace::named('Pastry')->id]);
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'pp', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $item->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);

        foreach (['item_sales', 'consumption'] as $key) {
            $t = $this->signIn('Kerry')->getJson("/api/reports/run/$key?scope=today&by=place")->assertOk()->json('report.tables.0');
            $this->assertSame('Pastry', $t['rows'][0]['name'], $key);
        }
        // an unknown grouping falls back to the default rather than failing
        $this->signIn('Kerry')->getJson('/api/reports/run/item_sales?scope=today&by=nonsense')->assertOk();
    }
}
