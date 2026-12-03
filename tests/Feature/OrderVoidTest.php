<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;

/** Delete (void) on the floor screens: needs ORDER_VOID, a reason, and refuses paid orders. */
class OrderVoidTest extends PosApiTestCase
{
    private function tab(string $as, string $name): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $name, 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();

        return $o;
    }

    private function void(int $o, array $body, string $as)
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('v', true)])
            ->postJson("/api/orders/$o/void", $body + ['revision' => Order::findOrFail($o)->revision]);
    }

    public function test_manager_voids_with_a_reason_and_it_shows_in_closed_list(): void
    {
        $o = $this->tab('Kerry', 'void-me');
        $this->void($o, ['reason' => 'ab'], 'Kerry')->assertStatus(422);
        $this->void($o, ['reason' => 'Guest left'], 'Kerry')->assertOk();
        $order = Order::findOrFail($o);
        $this->assertSame('voided', $order->status);
        $this->assertNotNull($order->closed_at);
        $rows = collect($this->signIn('Kerry')->getJson('/api/order-lists?state=closed')->assertOk()->json('orders'));
        $this->assertSame('voided', $rows->firstWhere('id', $o)['status']);
        $open = collect($this->signIn('Kerry')->getJson('/api/order-lists?state=open')->json('orders'))->pluck('id');
        $this->assertFalse($open->contains($o));
    }

    public function test_waiter_without_rights_needs_a_managers_pin(): void
    {
        $o = $this->tab('James', 'no-rights');
        $this->void($o, ['reason' => 'Guest left'], 'James')->assertStatus(403);
        $this->assertNotSame('voided', Order::findOrFail($o)->status);
        $this->void($o, ['reason' => 'Guest left', 'authorizer_pin' => '9999'], 'James')->assertStatus(403);
        $this->void($o, ['reason' => 'Guest left', 'authorizer_pin' => '1234'], 'James')->assertOk();
        $this->assertSame('voided', Order::findOrFail($o)->status);
    }

    public function test_a_voided_order_cannot_be_voided_again(): void
    {
        $o = $this->tab('Kerry', 'twice');
        $this->void($o, ['reason' => 'Guest left'], 'Kerry')->assertOk();
        $this->void($o, ['reason' => 'Guest left'], 'Kerry')->assertStatus(409);
    }

    public function test_a_paid_order_is_refused(): void
    {
        $o = $this->tab('Kerry', 'paid');
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);
        $this->void($o, ['reason' => 'Guest left'], 'Kerry')->assertStatus(409);
    }
}
