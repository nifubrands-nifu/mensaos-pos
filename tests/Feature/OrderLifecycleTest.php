<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\RestaurantTable;

class OrderLifecycleTest extends PosApiTestCase
{
    protected bool $demoOrders = true;

    public function test_open_order_for_free_table_and_audit_it(): void
    {
        $james = $this->staff('James');
        $table = RestaurantTable::where('label', '1')->firstOrFail();

        $id = $this->signIn($james)
            ->postJson('/api/orders/open', ['table_id' => $table->id, 'guest_count' => 3])
            ->assertOk()->json('order_id');

        $order = Order::findOrFail($id);
        $this->assertSame($james->id, $order->waiter_id);
        $this->assertSame(3, $order->guest_count);
        $this->assertSame('open', $order->status);

        $this->assertDatabaseHas('audit_log', [
            'event_type' => 'order_opened', 'order_id' => $id, 'actor_staff_id' => $james->id,
        ]);
    }

    public function test_cannot_open_a_table_that_is_taken_or_missing(): void
    {
        $taken = RestaurantTable::where('label', '3')->firstOrFail();
        $this->signIn('James')
            ->postJson('/api/orders/open', ['table_id' => $taken->id])->assertStatus(409);
        $this->postJson('/api/orders/open', ['table_id' => 99999])->assertStatus(404);
        $this->postJson('/api/orders/open', [])->assertStatus(400);
    }

    public function test_open_requires_the_F_CHO_permission(): void
    {
        $james = $this->staff('James');
        $james->permissions()->detach('F_CHO');
        $table = RestaurantTable::where('label', '2')->firstOrFail();

        $this->signIn($james)->postJson('/api/orders/open', ['table_id' => $table->id])
            ->assertStatus(403);
        $this->postJson('/api/tabs/create', ['tab_name' => 'x'])->assertStatus(403);
    }

    public function test_create_tab_uses_session_waiter_not_client_input(): void
    {
        $james = $this->staff('James');
        $id = $this->signIn($james)
            ->postJson('/api/tabs/create', ['tab_name' => 'dana', 'waiter_id' => $this->staff('Kerry')->id])
            ->assertOk()->json('order_id');

        $order = Order::findOrFail($id);
        $this->assertSame('tab', $order->order_type);
        $this->assertSame($james->id, $order->waiter_id);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'tab_created', 'order_id' => $id]);
    }

    public function test_tab_name_validation(): void
    {
        $this->signIn('James');
        $this->postJson('/api/tabs/create', ['tab_name' => '  '])->assertStatus(400);
        $this->postJson('/api/tabs/create', ['tab_name' => str_repeat('a', 61)])->assertStatus(400);
    }

    public function test_takeout_create_and_list(): void
    {
        $this->signIn('Lily')
            ->postJson('/api/takeout/create', ['customer_name' => 'Sam', 'customer_phone' => '555-0100'])
            ->assertOk();

        $res = $this->getJson('/api/takeout/list')->assertOk();
        $lily = collect($res->json('waiters'))->firstWhere('name', 'Lily');
        $this->assertSame('Sam', $lily['orders'][0]['customer_name']);
        $this->assertSame('555-0100', $lily['orders'][0]['customer_phone']);

        $this->postJson('/api/takeout/create', ['customer_name' => ''])->assertStatus(400);
    }

    private function emptyTab(string $as = 'James', string $name = 'temp'): Order
    {
        $id = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $name])->assertOk()->json('order_id');

        return Order::findOrFail($id);
    }

    public function test_owner_can_close_their_empty_order(): void
    {
        $order = $this->emptyTab();

        $this->postJson('/api/orders/close', ['order_id' => $order->id])->assertOk();

        $this->assertSame('closed', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->closed_at);
        $log = AuditLog::where('event_type', 'order_closed')->firstOrFail();
        $this->assertNull($log->authorizing_staff_id);
        $this->assertFalse($log->payload['closed_by_manager_override']);
    }

    public function test_an_order_with_items_cannot_be_closed_by_a_server_without_payment(): void
    {
        $order = Order::where('tab_name', 'kevin')->firstOrFail();

        $this->signIn('James')->postJson('/api/orders/close', ['order_id' => $order->id, 'reason' => 'guest left'])
            ->assertStatus(403)->assertJsonPath('code', 'PAYMENT_REQUIRED');
        $this->assertSame('open', $order->fresh()->status);
    }

    public function test_server_cannot_close_another_servers_order_but_manager_can_with_a_reason(): void
    {
        $order = Order::where('tab_name', 'michael')->firstOrFail(); // James's tab, has items

        $this->signIn('Lily')
            ->postJson('/api/orders/close', ['order_id' => $order->id])->assertStatus(403);

        $kerry = $this->staff('Kerry');
        $this->signIn($kerry)->postJson('/api/orders/close', ['order_id' => $order->id])
            ->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->postJson('/api/orders/close', ['order_id' => $order->id, 'reason' => 'walk-out, comped by manager'])->assertOk();

        $log = AuditLog::where('event_type', 'order_closed_unpaid')->firstOrFail();
        $this->assertSame($kerry->id, $log->authorizing_staff_id);
        $this->assertTrue($log->payload['closed_by_manager_override']);
        $this->assertSame('walk-out, comped by manager', $log->reason);
        $this->assertSame('walk-out, comped by manager', $order->fresh()->close_reason);
    }

    public function test_closing_twice_or_unknown_order(): void
    {
        $order = $this->emptyTab();
        $this->postJson('/api/orders/close', ['order_id' => $order->id])->assertOk();
        $this->postJson('/api/orders/close', ['order_id' => $order->id])->assertStatus(409);
        $this->postJson('/api/orders/close', ['order_id' => 99999])->assertStatus(404);
        $this->postJson('/api/orders/close', [])->assertStatus(400);
    }

    public function test_closing_a_table_order_frees_the_table(): void
    {
        $table = RestaurantTable::where('label', '1')->firstOrFail();
        $id = $this->signIn('James')->postJson('/api/orders/open', ['table_id' => $table->id])->assertOk()->json('order_id');
        $this->postJson('/api/orders/close', ['order_id' => $id])->assertOk();

        $this->postJson('/api/orders/open', ['table_id' => $table->id])->assertOk();
    }

    public function test_seeder_is_idempotent(): void
    {
        config(['pos.demo_orders' => true]);
        $this->seed(\Database\Seeders\DemoWorldSeeder::class);
        $this->seed(\Database\Seeders\DemoWorldSeeder::class);
        $this->assertSame(4, \App\Models\Staff::count());
        $this->assertSame(7, Order::count());
        $this->assertSame(30, RestaurantTable::count());
    }
}
