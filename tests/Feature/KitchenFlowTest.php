<?php

namespace Tests\Feature;

use App\Services\Kitchen\DelcoSteps;
use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Sync\SyncConfig;
use App\Services\Sync\SyncState;
use Illuminate\Support\Facades\DB;

/** Chefs, preparing -> ready -> served, dispatch vs auto-serve, and the collection/delivery steps on the customer display. */
class KitchenFlowTest extends PosApiTestCase
{
    private function config(array $kitchen = [], array $steps = []): void
    {
        $row = fn (string $code, string $name, array $d) => ['code' => $code, 'name' => $name, 'data' => $d, 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
        $e = [];
        if ($kitchen) {
            $e['kitchen_setting'] = [$row('KDS', 'Kitchen', $kitchen)];
        }
        foreach ($steps as $i => [$code, $name, $trigger]) {
            $e['display_step'][] = $row($code, $name, ['position' => $i + 1, 'trigger' => $trigger, 'applies_to' => 'both']);
        }
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => $e]);
        SyncConfig::forget();
    }

    private function sent(string $as = 'James', bool $takeout = false): int
    {
        $o = $takeout
            ? $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('t', true)])->postJson('/api/takeout/create', ['customer_name' => 'Wanjiru Kamau', 'customer_phone' => '0700', 'guest_count' => 1])->assertOk()->json('order_id')
            : $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 2])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();

        return $o;
    }

    private function h_post(string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson($url, $body);
    }

    private function line(int $order): OrderItem
    {
        return OrderItem::where('order_id', $order)->where('is_modifier', false)->firstOrFail();
    }

    private function chef(string $name = 'Kerry'): int
    {
        return $this->staff($name)->id;
    }

    public function test_a_chef_is_put_on_an_item_when_it_starts_and_shown_on_the_ticket(): void
    {
        $o = $this->sent();
        $l = $this->line($o)->id;
        $this->h_post("/api/kitchen/items/$l/status", ['status' => 'cooking'])->assertOk();         // Kerry holds KITCHEN_COOK: she is the chef
        $this->assertSame($this->chef(), $this->line($o)->chef_id);
        $this->assertNotNull($this->line($o)->assigned_at);
        $item = collect($this->signIn('Kerry')->getJson('/api/kitchen/board')->json('tickets'))->firstWhere('order_id', $o)['items'][0];
        $this->assertSame(['cooking', 'Kerry'], [$item['status'], $item['chef']]);
        $this->assertContains('Kerry', array_column($this->signIn('Kerry')->getJson('/api/kitchen/board')->json('chefs'), 'name'));
    }

    public function test_when_a_chef_is_required_the_item_cannot_start_or_be_bumped_without_one(): void
    {
        $this->config(['serve_mode' => 'dispatch', 'require_chef' => true]);
        $o = $this->sent();
        $l = $this->line($o)->id;
        $job = $this->line($o)->ticket_id;
        $this->h_post("/api/kitchen/items/$l/status", ['status' => 'cooking'], 'James')->assertStatus(422)->assertJsonPath('code', 'CHEF_REQUIRED');   // James is a server, not a chef
        $this->h_post("/api/kitchen/tickets/$job/bump", [], 'James')->assertStatus(422)->assertJsonPath('code', 'CHEF_REQUIRED');
        $this->assertSame('queued', $this->line($o)->status);
        $this->h_post("/api/kitchen/items/$l/status", ['status' => 'cooking', 'chef_id' => $this->chef('Lily')], 'James')->assertStatus(422)->assertJsonPath('code', 'CHEF_INVALID');   // Lily is not a chef either
        $this->h_post("/api/kitchen/items/$l/status", ['status' => 'cooking', 'chef_id' => $this->chef()], 'James')->assertOk();
        $this->assertSame('cooking', $this->line($o)->status);
    }

    public function test_in_dispatch_mode_bump_makes_ready_and_only_the_dispatch_screen_serves(): void
    {
        $this->config(['serve_mode' => 'dispatch', 'require_chef' => false]);
        $o = $this->sent();
        $l = $this->line($o)->id;
        $job = $this->line($o)->ticket_id;
        $this->h_post("/api/kitchen/items/$l/status", ['status' => 'served'])->assertStatus(409)->assertJsonPath('code', 'NOT_READY');
        $this->h_post("/api/kitchen/tickets/$job/bump")->assertOk();
        $this->assertSame('ready', $this->line($o)->status);
        $this->assertNotNull($this->line($o)->ready_at);
        $b = $this->signIn('Kerry')->getJson('/api/kitchen/board');
        $this->assertNull(collect($b->json('tickets'))->firstWhere('order_id', $o), 'a ready ticket leaves the kitchen board');
        $this->assertNotNull(collect($b->json('dispatch'))->firstWhere('order_id', $o), 'and waits on the dispatch screen');
        $this->assertSame('ready', $this->signIn('James')->getJson("/api/orders/$o")->json('order.items.0.state'));

        $this->h_post("/api/kitchen/tickets/$job/serve")->assertOk()->assertJsonPath('served', 1);
        $this->assertSame('served', $this->line($o)->status);
        $this->assertNull(collect($this->signIn('Kerry')->getJson('/api/kitchen/board')->json('dispatch'))->firstWhere('order_id', $o));
        $this->h_post("/api/kitchen/tickets/$job/serve")->assertStatus(404);                         // nothing left to serve
    }

    public function test_in_auto_mode_ready_items_are_served_after_the_delay(): void
    {
        $this->config(['serve_mode' => 'auto', 'auto_serve_seconds' => 30]);
        $o = $this->sent();
        $this->h_post('/api/kitchen/tickets/'.$this->line($o)->ticket_id.'/bump')->assertOk();
        $this->assertSame('ready', $this->line($o)->status);
        $this->travel(20)->seconds();
        $this->signIn('Kerry')->getJson('/api/kitchen/board')->assertOk();
        $this->assertSame('ready', $this->line($o)->status);                                       // not yet
        $this->travel(15)->seconds();
        $this->signIn('Kerry')->getJson('/api/kitchen/board')->assertOk();
        $this->assertSame('served', $this->line($o)->status);
        $this->assertNotNull($this->line($o)->served_at);
    }

    public function test_the_scheduled_command_serves_when_no_screen_is_polling_and_zero_delay_serves_at_once(): void
    {
        $this->config(['serve_mode' => 'auto', 'auto_serve_seconds' => 30]);
        $o = $this->sent();
        $this->h_post('/api/kitchen/tickets/'.$this->line($o)->ticket_id.'/bump')->assertOk();
        $this->travel(31)->seconds();
        $this->artisan('kitchen:autoserve')->assertExitCode(0);
        $this->assertSame('served', $this->line($o)->status);

        $this->config(['serve_mode' => 'auto', 'auto_serve_seconds' => 0]);
        $o2 = $this->sent();
        $this->h_post('/api/kitchen/tickets/'.$this->line($o2)->ticket_id.'/bump')->assertOk();
        $this->assertSame('served', $this->line($o2)->status);
    }

    public function test_recall_takes_a_ticket_back_and_clears_the_chef(): void
    {
        $this->config(['serve_mode' => 'dispatch']);
        $o = $this->sent();
        $job = $this->line($o)->ticket_id;
        $this->h_post("/api/kitchen/tickets/$job/bump")->assertOk();
        $this->assertNotNull($this->line($o)->chef_id);
        $this->h_post("/api/kitchen/tickets/$job/recall")->assertOk();
        $this->assertSame(['queued', null], [$this->line($o)->status, $this->line($o)->chef_id]);
    }

    public function test_collection_orders_follow_the_steps_in_order_and_manual_steps_gate_the_next(): void
    {
        $this->config(['serve_mode' => 'dispatch'], [['received', 'Received', 'received'], ['preparing', 'Preparing', 'preparing'], ['packaging', 'Packaging', 'manual'], ['ready', 'Ready', 'ready']]);
        $o = $this->sent('James', true);
        $l = $this->line($o)->id;
        $cur = fn () => $this->signIn('James')->getJson('/api/display/board')->json('orders.0.current');
        $this->assertSame('received', $cur());
        $this->h_post("/api/kitchen/items/$l/status", ['status' => 'cooking'])->assertOk();
        $this->assertSame('preparing', $cur());
        $this->h_post("/api/kitchen/orders/$o/step", ['step' => 'packaging'])->assertOk()->assertJsonPath('state.current', 'packaging');
        $this->h_post("/api/kitchen/items/$l/status", ['status' => 'ready'])->assertOk();
        $this->assertSame('ready', $cur());
        $this->assertSame(['Received', 'Preparing', 'Packaging', 'Ready'], array_column($this->signIn('James')->getJson('/api/display/board')->json('steps.collection'), 'name'));
    }

    public function test_ready_does_not_show_while_a_manual_step_before_it_is_still_waiting(): void
    {
        $this->config(['serve_mode' => 'dispatch'], [['received', 'Received', 'received'], ['packaging', 'Packaging', 'manual'], ['ready', 'Ready', 'ready']]);
        $o = $this->sent('James', true);
        $this->h_post('/api/kitchen/tickets/'.$this->line($o)->ticket_id.'/bump')->assertOk();         // kitchen done
        $b = $this->signIn('James')->getJson('/api/display/board')->json('orders.0');
        $this->assertSame('received', $b['current']);                                                // still waiting for packaging
        $d = collect($this->signIn('Kerry')->getJson('/api/kitchen/board')->json('dispatch'))->firstWhere('order_id', $o);
        $this->assertSame('packaging', $d['delco_step']['code']);                                    // the dispatch screen offers it
        $this->h_post("/api/kitchen/orders/$o/step", ['step' => 'ready'])->assertStatus(409);           // only the next step, and only if it is manual
        $this->h_post("/api/kitchen/orders/$o/step", ['step' => 'packaging'])->assertOk();
        $this->assertSame('ready', $this->signIn('James')->getJson('/api/display/board')->json('orders.0.current'));
    }

    public function test_a_served_order_leaves_the_display_after_the_hold_and_names_are_first_names_only(): void
    {
        $this->config(['serve_mode' => 'auto', 'auto_serve_seconds' => 0, 'display_hold_seconds' => 60]);
        $o = $this->sent('James', true);
        $this->h_post('/api/kitchen/tickets/'.$this->line($o)->ticket_id.'/bump')->assertOk();         // ready, then served at once
        $b = $this->signIn('James')->getJson('/api/display/board')->json('orders');
        $this->assertCount(1, $b);
        $this->assertTrue($b[0]['finished']);
        $this->assertSame('Wanjiru', $b[0]['first_name']);
        $this->assertArrayNotHasKey('phone', $b[0]);
        $this->travel(61)->seconds();
        $this->assertSame([], $this->signIn('James')->getJson('/api/display/board')->json('orders'));
    }

    public function test_steps_are_not_available_for_dine_in_orders_and_need_the_kitchen_permission(): void
    {
        $o = $this->sent();
        $this->h_post("/api/kitchen/orders/$o/step", ['step' => 'packaging'])->assertStatus(422)->assertJsonPath('code', 'NOT_DELCO');
        DB::table('staff_permissions')->where('staff_id', $this->staff('Lily')->id)->where('permission_code', 'KITCHEN_VIEW')->delete();
        $this->h_post("/api/kitchen/orders/$o/step", ['step' => 'packaging'], 'Lily')->assertStatus(403);
        $this->h_post("/api/kitchen/tickets/1/serve", [], 'Lily')->assertStatus(403);
    }

    public function test_the_chef_production_report_counts_what_each_chef_made(): void
    {
        $this->config(['serve_mode' => 'dispatch']);
        $o = $this->sent();
        $this->h_post('/api/kitchen/tickets/'.$this->line($o)->ticket_id.'/bump')->assertOk();
        $r = $this->signIn('Kerry')->getJson('/api/reports/run/chef_production?scope=today')->assertOk()->json('report');
        $this->assertFalse($r['empty']);
        $this->assertSame(['Kerry', 1], [$r['tables'][0]['rows'][0]['name'], $r['tables'][0]['rows'][0]['lines']]);
        $this->assertSame('Lemon Cake', $r['tables'][1]['rows'][0]['item']);
    }

    public function test_the_default_steps_apply_when_the_back_office_sets_none(): void
    {
        $this->config();
        $o = $this->sent('James', true);
        $this->assertSame(['Received', 'Preparing', 'Ready'], array_column($this->signIn('James')->getJson('/api/display/board')->json('steps.delivery'), 'name'));
    }
    public function test_quick_service_is_paid_first_then_sent_to_the_kitchen_and_tracked_on_the_display(): void
    {
        $this->config();
        $q = $this->signIn('Kerry')->postJson('/api/orders/quick')->assertOk()->json('order_id');
        $item = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($q)->revision;
        $this->signIn('Kerry')->postJson("/api/orders/$q/items", ['item_id' => $item, 'revision' => $rev()])->assertOk();

        // Send is refused and a printed bill does not send it either.
        $this->signIn('Kerry')->postJson("/api/orders/$q/fire", ['revision' => $rev()])->assertStatus(409)->assertJsonPath('code', 'PAY_FIRST');
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('g', true)])->postJson("/api/orders/$q/guest-bill", []);
        $this->assertSame(0, OrderItem::where('order_id', $q)->where('is_modifier', false)->where('status', '!=', OrderItem::NEW)->count());

        // Full payment sends it, and the display shows it on the quick service steps.
        $this->h_post("/api/orders/$q/payments", ['plugin_id' => 'cash'])->assertStatus(201);
        $this->assertSame(1, OrderItem::where('order_id', $q)->where('is_modifier', false)->where('status', '!=', OrderItem::NEW)->count());
        $b = $this->signIn('Kerry')->getJson('/api/display/board')->assertOk();
        $this->assertSame('quick', $b->json('orders.0.kind'));
        $this->assertSame(['Received', 'Preparing', 'Ready'], array_column($b->json('steps.quick'), 'name'));
    }

    public function test_display_steps_can_be_limited_to_quick_service(): void
    {
        $row = fn (string $code, string $applies) => ['code' => $code, 'name' => ucfirst($code), 'data' => ['position' => 1, 'trigger' => 'received', 'applies_to' => $applies], 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['display_step' => [$row('queue', 'quick'), $row('packed', 'both'), $row('every', 'all')]]]);
        SyncConfig::forget();
        $this->assertSame(['every', 'queue'], array_column(DelcoSteps::steps('quick'), 'code'));
        $this->assertSame(['every', 'packed'], array_column(DelcoSteps::steps('collection'), 'code'));
    }
}
