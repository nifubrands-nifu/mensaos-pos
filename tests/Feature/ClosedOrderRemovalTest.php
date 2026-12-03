<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;

/** Closed-order delete and return (guide: Order Return / Order Removal). Written but never executed in the build environment. */
class ClosedOrderRemovalTest extends PosApiTestCase
{
    private function closedPaid(string $as = 'Kerry'): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();
        $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);

        return $o;
    }

    private function remove(int $o, string $mode, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('c', true)])->postJson("/api/orders/$o/closed/$mode", $body + ['reason' => 'Guest returned it', 'comment' => 'Wrong dish']);
    }

    public function test_a_manager_deletes_a_closed_order_and_every_payment_is_paid_back(): void
    {
        $o = $this->closedPaid();
        $this->remove($o, 'delete')->assertOk();
        $this->assertSame('voided', Order::find($o)->status);
        $paid = Payment::where('order_id', $o)->firstOrFail();
        $this->assertSame((int) round($paid->amount * 100), Refund::refundedCents($paid->id));
        $this->assertDatabaseHas('audit_log', ['event_type' => 'order_closed_deleted']);
    }

    public function test_a_server_needs_a_confirming_pin_and_cannot_skip_reason_or_comment(): void
    {
        $o = $this->closedPaid('James');
        $this->remove($o, 'delete', [], 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->remove($o, 'delete', ['comment' => ''], 'James')->assertStatus(422);
        $this->remove($o, 'delete', ['authorizer_pin' => '1234'], 'James')->assertOk();
        $this->assertSame('voided', Order::find($o)->status);
    }

    public function test_only_a_closed_order_can_be_deleted(): void
    {
        $open = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'x', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->remove($open, 'delete')->assertStatus(409);
    }

    public function test_return_opens_a_new_order_with_the_same_items(): void
    {
        $o = $this->closedPaid();
        $new = $this->remove($o, 'return')->assertOk()->json('order_id');
        $this->assertNotSame($o, $new);
        $this->assertSame('voided', Order::find($o)->status);
        $this->assertSame('open', Order::find($new)->status);
        $this->assertSame(1, Order::find($new)->items()->where('is_modifier', false)->count());
    }

    public function test_the_closed_list_needs_the_view_right(): void
    {
        $this->signIn('James')->getJson('/api/order-lists?state=closed')->assertOk();
    }
}
