<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;

/** Open orders and Closed orders (Cash register menu). */
class OrderListsTest extends PosApiTestCase
{
    private function tabWithCake(string $as, string $name, bool $pay = false): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $name, 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        if ($pay) {
            $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();
            $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);
        }

        return $o;
    }

    public function test_open_list_shows_live_orders_and_a_waiter_sees_only_their_own(): void
    {
        $mine = $this->tabWithCake('James', 'james-tab');
        $other = $this->tabWithCake('Kerry', 'kerry-tab');

        $ids = collect($this->signIn('James')->getJson('/api/order-lists?state=open')->assertOk()->assertJsonPath('scope', 'mine')->json('orders'))->pluck('id');
        $this->assertTrue($ids->contains($mine));
        $this->assertFalse($ids->contains($other));

        $all = collect($this->signIn('Kerry')->getJson('/api/order-lists?state=open')->assertOk()->assertJsonPath('scope', 'all')->json('orders'))->pluck('id');
        $this->assertTrue($all->contains($mine) && $all->contains($other));
        $this->signIn('James')->getJson("/api/order-lists/$other")->assertStatus(403);
        $this->signIn('Kerry')->getJson("/api/order-lists/$mine")->assertOk()->assertJsonPath('order.tab_name', 'james-tab');
    }

    public function test_closed_list_shows_todays_paid_orders_with_how_they_were_paid(): void
    {
        $paid = $this->tabWithCake('Kerry', 'paid-tab', true);
        $open = $this->tabWithCake('Kerry', 'still-open');

        $this->assertSame('closed', Order::findOrFail($paid)->status);
        $rows = collect($this->signIn('Kerry')->getJson('/api/order-lists?state=closed')->assertOk()->json('orders'));
        $this->assertTrue($rows->pluck('id')->contains($paid));
        $this->assertFalse($rows->pluck('id')->contains($open));
        $row = $rows->firstWhere('id', $paid);
        $this->assertSame('6.00', $row['paid']);
        $this->assertCount(1, $row['methods']);
        $this->assertFalse($row['unpaid_close']);
        $this->signIn('Kerry')->getJson('/api/order-lists?state=closed&q=paid-tab')->assertJsonPath('count', 1);
        $this->signIn('Kerry')->getJson('/api/order-lists?state=closed&from=2001-01-01&to=2001-01-02')->assertJsonPath('count', 0);
        $this->signIn('Kerry')->getJson('/api/order-lists?state=closed')->assertJsonPath('can_refund', true);
    }

    public function test_search_by_order_number_and_validation(): void
    {
        $o = $this->tabWithCake('Kerry', 'findme');
        $this->signIn('Kerry')->getJson("/api/order-lists?state=open&q=$o")->assertJsonPath('orders.0.id', $o);
        $this->signIn('Kerry')->getJson('/api/order-lists?state=nonsense')->assertStatus(422);
        $this->signOut()->getJson('/api/order-lists?state=open')->assertStatus(401);
    }

    public function test_closed_list_filters_by_cashier_payment_status_and_method(): void
    {
        $paid = $this->tabWithCake('Kerry', 'paid-tab', true);
        $get = fn (string $qs) => $this->signIn('Kerry')->getJson('/api/order-lists?state=closed&'.$qs)->assertOk();

        $get('pay=paid')->assertJsonPath('count', 1)->assertJsonPath('orders.0.id', $paid);
        $get('pay=unpaid')->assertJsonPath('count', 0);
        $get('pay=refunded')->assertJsonPath('count', 0);
        $get('method='.urlencode(\App\Models\Payment::where('order_id', $paid)->value('tender_label')))->assertJsonPath('count', 1);
        $get('method=Nonexistent')->assertJsonPath('count', 0);
        $get('cashier_id='.Order::findOrFail($paid)->closed_by_staff_id)->assertJsonPath('count', 1);
        $get('cashier_id=999999')->assertJsonPath('count', 0);
        $this->signIn('Kerry')->getJson('/api/order-lists?state=closed&pay=bogus')->assertStatus(422);
    }
}
