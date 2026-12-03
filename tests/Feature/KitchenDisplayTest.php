<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use Illuminate\Support\Facades\DB;

/** Phase 9: kitchen display on real order data, and the customer display feed. */
class KitchenDisplayTest extends PosApiTestCase
{
    private function sentOrder(string $as = 'James', string $sku = 'lemon-cake', bool $takeout = false): int
    {
        $o = $takeout
            ? $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('t', true)])->postJson('/api/takeout/create', ['customer_name' => 'Wanjiru Kamau', 'customer_phone' => '0700', 'guest_count' => 2])->assertOk()->json('order_id')
            : $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 2])->assertOk()->json('order_id');
        $id = Item::where('sku', $sku)->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();

        return $o;
    }

    private function board(string $as = 'Kerry')
    {
        return $this->signIn($as)->getJson('/api/kitchen/board')->assertOk();
    }

    private function ticketFor(int $order): ?array
    {
        return collect($this->board()->json('tickets'))->firstWhere('order_id', $order);
    }

    private function h_post(string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson($url, $body);
    }

    public function test_firing_creates_a_ticket_the_board_shows(): void
    {
        $o = $this->sentOrder();
        $t = $this->ticketFor($o);
        $this->assertNotNull($t);
        $this->assertSame("$o-1", $t['ticket_no']);
        $this->assertSame('Lemon Cake', $t['items'][0]['name']);
        $this->assertSame('queued', $t['items'][0]['status']);
        $this->assertSame(2, $t['guests']);
        $this->assertSame('James', $t['waiter']);
        $this->assertSame(PrintJob::where('order_id', $o)->value('id'), OrderItem::where('order_id', $o)->value('ticket_id'));
    }

    public function test_an_item_moves_through_cooking_and_served_and_the_order_screen_sees_it(): void
    {
        $o = $this->sentOrder();
        $line = $this->ticketFor($o)['items'][0]['id'];

        $this->h_post("/api/kitchen/items/$line/status", ['status' => 'cooking'])->assertOk()->assertJsonPath('item.status', 'cooking');
        $this->assertSame('cooking', $this->signIn('James')->getJson("/api/orders/$o")->json('order.items.0.state'));
        $this->assertNotNull(OrderItem::find($line)->cooking_at);

        $this->h_post("/api/kitchen/items/$line/status", ['status' => 'served'])->assertOk();
        $this->assertSame('served', $this->signIn('James')->getJson("/api/orders/$o")->json('order.items.0.state'));
        $this->assertNull($this->ticketFor($o), 'a fully served ticket leaves the board');
        $this->assertDatabaseHas('audit_log', ['event_type' => 'kitchen_item_status']);
    }

    public function test_bump_serves_everything_and_recall_brings_it_back(): void
    {
        $o = $this->sentOrder();
        $job = $this->ticketFor($o)['id'];
        $this->h_post("/api/kitchen/tickets/$job/bump")->assertOk();
        $this->assertNull($this->ticketFor($o));
        $this->assertContains($o, array_column($this->board()->json('recalled'), 'order_id'));
        $this->assertSame('served', OrderItem::where('order_id', $o)->first()->status);

        $this->h_post("/api/kitchen/tickets/$job/recall")->assertOk();
        $this->assertNotNull($this->ticketFor($o));
        $this->assertSame('queued', OrderItem::where('order_id', $o)->first()->status);
    }

    public function test_deleting_a_sent_item_raises_a_cancel_ticket_until_the_kitchen_acknowledges_it(): void
    {
        $o = $this->sentOrder('Kerry');
        $line = OrderItem::where('order_id', $o)->value('id');
        $this->signIn('Kerry')->deleteJson("/api/orders/$o/items/$line", ['revision' => Order::find($o)->revision, 'reason' => 'guest changed their mind'])->assertOk();

        $cancels = $this->board()->json('cancels');
        $this->assertCount(1, $cancels);
        $this->h_post('/api/kitchen/cancels/'.$cancels[0]['id'].'/ack')->assertOk();
        $this->assertCount(0, $this->board()->json('cancels'));
    }

    public function test_demo_orders_sent_before_tickets_existed_still_show_up(): void
    {
        config(['pos.demo_orders' => true]);
        $this->seed(\Database\Seeders\DemoOrderSeeder::class);
        $this->assertNotEmpty($this->board()->json('tickets'));
    }

    public function test_the_kitchen_needs_its_permission(): void
    {
        DB::table('staff_permissions')->where('staff_id', $this->staff('Lily')->id)->where('permission_code', 'KITCHEN_VIEW')->delete();
        $this->signIn('Lily')->getJson('/api/kitchen/board')->assertStatus(403);
    }

    public function test_weight_correction_is_refused_for_items_not_flagged_for_it(): void
    {
        $o = $this->sentOrder('Kerry');
        $line = OrderItem::where('order_id', $o)->value('id');
        $this->h_post("/api/kitchen/items/$line/weight", ['net_kg' => 0.4, 'reason' => 'lost water'])->assertStatus(422)->assertJsonPath('code', 'WEIGHT_ADJUST_NOT_ALLOWED');
    }

    public function test_the_customer_display_follows_the_live_order_then_the_kitchen(): void
    {
        $this->signIn('James')->getJson('/api/display/current')->assertOk();
        $o = $this->sentOrder('James', 'lemon-cake', true);
        $d = $this->signIn('James')->getJson('/api/display/current')->assertOk();
        $this->assertSame('building', $d->json('state'));
        $this->assertSame('Lemon Cake', $d->json('order.lines.0.name'));
        $this->assertSame('6.00', $d->json('order.total'));

        $this->signIn('James')->withHeaders(['Idempotency-Key' => 'pay-1'])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash'])->assertStatus(201);
        $p = $this->signIn('James')->getJson('/api/display/current');
        $this->assertSame('progress', $p->json('state'));
        $this->assertSame('received', $p->json('progress.step'));
        $this->assertSame(['Received', 'Preparing', 'Ready'], array_column($p->json('progress.steps'), 'name'));

        OrderItem::where('order_id', $o)->update(['status' => 'cooking']);
        $this->assertSame('preparing', $this->signIn('James')->getJson('/api/display/current')->json('progress.step'));
        OrderItem::where('order_id', $o)->update(['status' => 'served', 'served_at' => now()]);
        $this->assertSame('ready', $this->signIn('James')->getJson('/api/display/current')->json('progress.step'));
    }

    public function test_the_customer_display_is_only_for_collection_and_delivery_orders(): void
    {
        $o = $this->sentOrder('James');                                  // a tab: not shown
        $this->assertSame('welcome', $this->signIn('James')->getJson('/api/display/current')->json('state'));
        $this->assertSame([], $this->signIn('James')->getJson('/api/display/board')->json('orders'));
    }

    public function test_the_customer_display_never_shows_another_servers_order(): void
    {
        $this->sentOrder('Kerry');
        $this->assertSame('welcome', $this->signIn('Eugene')->getJson('/api/display/current')->json('state'));
    }
}
