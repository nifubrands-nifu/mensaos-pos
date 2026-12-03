<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;

/** Audit of split, move, merge and transfer: money already taken must stay with the order it was taken on. */
class Audit1TransfersTest extends PosApiTestCase
{
    private function tab(string $name, int $items = 2): int
    {
        $id = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $name, 'guest_count' => 1])->assertOk()->json('order_id');
        for ($i = 0; $i < $items; $i++) {
            $this->signIn('Kerry')->postJson("/api/orders/$id/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($id)->revision])->assertOk();
        }
        $this->signIn('Kerry')->postJson("/api/orders/$id/fire", ['revision' => Order::findOrFail($id)->revision])->assertOk();

        return $id;
    }

    private function partPay(int $id): void
    {
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$id/payments", ['plugin_id' => 'cash', 'amount' => 1, 'fields' => []])->assertStatus(201);
    }

    public function test_a_part_paid_order_cannot_be_merged_away_or_have_items_moved_off(): void
    {
        $a = $this->tab('A');
        $b = $this->tab('B');
        $this->partPay($a);
        $r = $this->signIn('Kerry')->postJson("/api/orders/$a/merge", ['revision' => Order::findOrFail($a)->revision, 'dest_order_id' => $b, 'authorizer_pin' => '1234']);
        $r->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_TAKEN');
        $this->assertSame('open', Order::findOrFail($a)->status === 'cancelled' ? 'cancelled' : 'open');   // not cancelled
        $this->assertSame(2, \App\Models\OrderItem::where('order_id', $a)->where('is_modifier', false)->count());
    }

    public function test_an_order_without_payments_still_merges_and_the_part_paid_one_can_be_the_destination(): void
    {
        $a = $this->tab('A');
        $b = $this->tab('B');
        $this->partPay($b);
        $this->signIn('Kerry')->postJson("/api/orders/$a/merge", ['revision' => Order::findOrFail($a)->revision, 'dest_order_id' => $b, 'authorizer_pin' => '1234'])->assertOk();
        $this->assertSame(4, \App\Models\OrderItem::where('order_id', $b)->where('is_modifier', false)->count());
        $this->assertSame('cancelled', Order::findOrFail($a)->status);
    }
}
