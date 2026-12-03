<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;

/** The sell screen's scan finds an item by its barcode or, for QR codes that carry a link, by its SKU. */
class ScanLookupTest extends PosApiTestCase
{
    public function test_a_code_finds_the_item_by_barcode_or_sku(): void
    {
        $item = Item::where('sku', 'lemon-cake')->firstOrFail();
        $item->forceFill(['barcode' => '6001234567890'])->save();
        $this->signIn('James')->getJson('/api/catalog/barcode/6001234567890')->assertOk()->assertJsonPath('item.id', $item->id);
        $this->signIn('James')->getJson('/api/catalog/barcode/lemon-cake')->assertOk()->assertJsonPath('item.id', $item->id);
        $this->signIn('James')->getJson('/api/catalog/barcode/nothing-here')->assertStatus(404);
    }

    public function test_an_inactive_item_is_not_found(): void
    {
        $item = Item::where('sku', 'lemon-cake')->firstOrFail();
        $item->forceFill(['is_active' => false])->save();
        $this->signIn('James')->getJson('/api/catalog/barcode/lemon-cake')->assertStatus(404);
    }
}
