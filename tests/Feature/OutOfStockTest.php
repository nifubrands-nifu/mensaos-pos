<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Catalog\Item;
use App\Models\Catalog\OutOfStock;
use App\Support\AuditEvents;

class OutOfStockTest extends PosApiTestCase
{
    private function itemId(string $sku): int
    {
        return Item::where('sku', $sku)->firstOrFail()->id;
    }

    public function test_marking_an_item_out_is_listed_flagged_in_the_menu_and_audited(): void
    {
        $id = $this->itemId('lemon-cake');
        $james = $this->staff('James');

        $this->signIn($james)->putJson("/api/out-of-stock/$id", ['balance' => null])
            ->assertOk()->assertJsonPath('entry.name', 'Lemon Cake')->assertJsonPath('entry.set_by', 'James');

        $list = $this->getJson('/api/out-of-stock')->assertOk()->json('entries');
        $this->assertSame(['Lemon Cake'], array_column($list, 'name'));
        $this->assertNull($list[0]['balance']);

        $menu = collect($this->getJson('/api/catalog/menu')->json('quick_menus.0.items'));
        $this->assertTrue($menu->firstWhere('sku', 'lemon-cake')['out_of_stock']);
        $this->assertFalse($menu->firstWhere('sku', 'bbq-pizza')['out_of_stock']);

        $log = AuditLog::where('event_type', AuditEvents::OOS_SET)->firstOrFail();
        $this->assertSame($james->id, $log->actor_staff_id);
        $this->assertSame('item', $log->entity_type);
        $this->assertSame($id, $log->entity_id);
    }

    public function test_setting_a_balance_updates_the_same_row(): void
    {
        $id = $this->itemId('craft-ale');
        $this->signIn('James')->putJson("/api/out-of-stock/$id", ['balance' => null])->assertOk();
        $this->putJson("/api/out-of-stock/$id", ['balance' => 4.5])->assertOk();

        $this->assertSame(1, OutOfStock::count());
        $this->assertSame('4.500', OutOfStock::first()->balance);
        $log = AuditLog::where('event_type', AuditEvents::OOS_SET)->latest('id')->first();
        $this->assertSame(['balance' => null], $log->before_json);
        $this->assertEquals(['balance' => 4.5], $log->after_json);
    }

    public function test_bad_balance_and_unknown_item_are_rejected(): void
    {
        $id = $this->itemId('craft-ale');
        $this->signIn('James')->putJson("/api/out-of-stock/$id", ['balance' => -1])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->putJson("/api/out-of-stock/$id", ['balance' => 'lots'])->assertStatus(422);
        $this->putJson('/api/out-of-stock/999999', ['balance' => null])->assertStatus(404);
        $this->assertSame(0, OutOfStock::count());
    }

    public function test_delete_one_and_clear_all_are_audited(): void
    {
        $a = $this->itemId('craft-ale');
        $b = $this->itemId('berry-wine');
        $this->signIn('Kerry')->putJson("/api/out-of-stock/$a", ['balance' => null]);
        $this->putJson("/api/out-of-stock/$b", ['balance' => null]);

        $this->deleteJson("/api/out-of-stock/$a")->assertOk();
        $this->assertSame([$b], OutOfStock::pluck('item_id')->all());

        $this->deleteJson('/api/out-of-stock')->assertOk();
        $this->assertSame(0, OutOfStock::count());
        $this->assertSame(2, AuditLog::where('event_type', AuditEvents::OOS_CLEARED)->count());

        // Clearing an already-empty list is a no-op, not an error and not an audit row.
        $this->deleteJson('/api/out-of-stock')->assertOk();
        $this->assertSame(2, AuditLog::where('event_type', AuditEvents::OOS_CLEARED)->count());
    }

    public function test_writes_require_authentication(): void
    {
        $id = $this->itemId('craft-ale');
        $this->putJson("/api/out-of-stock/$id", ['balance' => null])->assertStatus(401);
        $this->deleteJson('/api/out-of-stock')->assertStatus(401);
    }
}
