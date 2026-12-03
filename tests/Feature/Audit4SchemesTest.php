<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Catalog\ModifierOption;
use App\Models\Catalog\Size;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/** Audit area 4: a default option blocked at the chosen size must not stay included or be charged. */
class Audit4SchemesTest extends PosApiTestCase
{
    public function test_default_option_blocked_at_size_is_removed(): void
    {
        $r = $this->signIn('Kerry');
        $res = $r->postJson('/api/tabs/create', ['tab_name' => 'a4'])->assertOk();
        $orderId = $res->json('order_id');
        $rev = Order::findOrFail($orderId)->revision;

        $item = Item::where('sku', 'margherita-pizza')->firstOrFail();
        $small = Size::where('name', '30 cm')->firstOrFail()->id;
        $opt = ModifierOption::where('name', 'Thin crust')->firstOrFail();

        // Make the blocked option a default one for this test.
        $opt->update(['default_qty' => 1]);

        $out = $r->postJson("/api/orders/$orderId/items", [
            'item_id' => $item->id, 'size_id' => $small, 'revision' => $rev,
        ])->assertOk();

        $line = $out->json('order.items.0.id');
        $stored = DB::table('order_items')->where('parent_id', $line)
            ->where('option_id', $opt->id)->first();
        $this->assertNotNull($stored, 'blocked default option is recorded as removed');
        $this->assertSame(0, (int) $stored->qty);
        $this->assertSame('9.00', $out->json('order.items.0.unit_price'));
    }
}
