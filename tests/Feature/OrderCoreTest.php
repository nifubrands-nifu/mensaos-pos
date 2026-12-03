<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Catalog\Item;
use App\Models\Catalog\ModifierGroup;
use App\Models\Catalog\OutOfStock;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Services\Orders\TotalsService;

class OrderCoreTest extends PosApiTestCase
{
    private int $orderId;

    private int $rev;

    /** Opens an empty tab as $as and remembers its id and revision. */
    private function tab(string $as = 'James'): void
    {
        $r = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName()])->assertOk();
        $this->orderId = $r->json('order_id');
        $this->rev = Order::findOrFail($this->orderId)->revision;
    }

    private function h_id(string $sku): int
    {
        return Item::where('sku', $sku)->firstOrFail()->id;
    }

    private function optionId(string $name): int
    {
        return \App\Models\Catalog\ModifierOption::where('name', $name)->firstOrFail()->id;
    }

    /** Sends a change with the current revision and keeps the revision in step. */
    private function send(string $method, string $path, array $body = [], array $headers = [])
    {
        $r = $this->json($method, "/api/orders/{$this->orderId}$path", $body + ['revision' => $this->rev], $headers);
        if ($r->status() === 200 && $r->json('order.revision')) {
            $this->rev = $r->json('order.revision');
        }

        return $r;
    }

    private function add(string $sku, array $extra = [])
    {
        return $this->send('POST', '/items', ['item_id' => $this->h_id($sku)] + $extra);
    }

    // ---------------------------------------------------------------- totals

    public function test_totals_service_rounds_half_up_in_cents(): void
    {
        $this->tab();
        $this->add('margherita-pizza', ['qty' => 2, 'modifier_option_ids' => [$this->optionId('Cheddar'), $this->optionId('Parmesan')]])->assertOk();
        $r = $this->send('POST', '/adjustments', ['discount_pct' => 10, 'surcharge_pct' => 5])->assertOk();

        // (11.00 + 0.50 + 0.60) x 2 = 24.20; -10% = 21.78; +5% = 1.089 -> 1.09; total 22.87
        $t = $r->json('order.totals');
        $this->assertSame(['24.20', '2.42', '1.09', '22.87'], [$t['subtotal'], $t['discount'], $t['surcharge'], $t['total']]);
        $this->assertSame('22.87', $this->getJson("/api/orders/{$this->orderId}/totals")->json('totals.total'));
    }

    public function test_tax_inclusive_and_exclusive(): void
    {
        $this->tab();
        $this->add('margherita-pizza', ['qty' => 2, 'modifier_option_ids' => [$this->optionId('Cheddar'), $this->optionId('Parmesan')]])->assertOk();
        $this->send('POST', '/adjustments', ['discount_pct' => 10, 'surcharge_pct' => 5])->assertOk();
        $order = Order::with('items')->find($this->orderId);

        config(['pos.tax_rate' => 20, 'pos.tax_inclusive' => true]);
        $inc = app(TotalsService::class)->forOrder($order);
        $this->assertSame(['3.81', '22.87'], [$inc['tax'], $inc['total']]);

        config(['pos.tax_inclusive' => false]);
        $exc = app(TotalsService::class)->forOrder($order);
        $this->assertSame(['4.57', '27.44'], [$exc['tax'], $exc['total']]);
    }

    public function test_adjustments_need_F_ID_and_are_audited(): void
    {
        $this->tab('Lily');
        $this->signIn('Lily')->staff('Lily')->permissions()->detach('F_ID');
        $this->send('POST', '/adjustments', ['discount_pct' => 5, 'surcharge_pct' => 0])->assertStatus(403);

        $this->tab('James');
        $this->send('POST', '/adjustments', ['discount_pct' => 5, 'surcharge_pct' => 0])->assertOk();
        $log = AuditLog::where('event_type', 'discount_applied')->firstOrFail();
        $this->assertEquals(['discount_pct' => 5.0, 'surcharge_pct' => 0.0], $log->after_json);
        $this->send('POST', '/adjustments', ['discount_pct' => 150, 'surcharge_pct' => 0])->assertStatus(422);
    }

    // ----------------------------------------------------------------- items

    public function test_server_resolves_the_price_and_ignores_the_browser(): void
    {
        $this->tab();
        $r = $this->add('margherita-pizza', ['price' => 0.01, 'unit_price' => 0.01])->assertOk();

        $line = $r->json('order.items.0');
        $this->assertSame(['Margherita Pizza', '11.00', 'new'], [$line['name'], $line['unit_price'], $line['state']]);
        $this->assertSame('11.00', $r->json('order.totals.total'));
    }

    public function test_sizes_default_and_explicit(): void
    {
        $this->tab();
        $coffee = Item::where('sku', 'barley-coffee')->with('sizeScale.sizes')->firstOrFail();
        $large = $coffee->sizeScale->sizes->firstWhere('name', 'Large');

        $this->add('barley-coffee')->assertOk()->assertJsonPath('order.items.0.size', 'Medium')->assertJsonPath('order.items.0.unit_price', '4.00');
        $this->add('barley-coffee', ['size_id' => $large->id])->assertOk()->assertJsonPath('order.items.1.unit_price', '4.50');
        $this->add('craft-ale', ['size_id' => $large->id])->assertStatus(422)->assertJsonPath('code', 'BAD_SIZE');
    }

    public function test_modifier_rules(): void
    {
        $this->tab();
        $this->add('margherita-pizza', ['modifier_option_ids' => [$this->optionId('Basil')]])->assertOk();
        $this->add('margherita-pizza', ['modifier_option_ids' => [999999]])->assertStatus(422)->assertJsonPath('code', 'BAD_MODIFIER');

        ModifierGroup::where('code', 'toppings')->update(['max_select' => 1]);
        $this->add('margherita-pizza', ['modifier_option_ids' => [$this->optionId('Basil'), $this->optionId('Cheddar')]])
            ->assertStatus(422)->assertJsonPath('code', 'MODIFIER_MAX');

        ModifierGroup::where('code', 'preparation')->update(['min_select' => 1]);
        $this->add('margherita-pizza', ['modifier_option_ids' => [$this->optionId('Basil')]])
            ->assertStatus(422)->assertJsonPath('code', 'MODIFIER_MIN');
    }

    public function test_out_of_stock_is_enforced_by_the_server(): void
    {
        $this->tab();
        OutOfStock::create(['item_id' => $this->h_id('lemon-cake'), 'balance' => null]);
        $this->add('lemon-cake')->assertStatus(422)->assertJsonPath('code', 'ITEM_OUT_OF_STOCK');

        OutOfStock::where('item_id', $this->h_id('lemon-cake'))->update(['balance' => 1]);
        $this->add('lemon-cake', ['qty' => 2])->assertStatus(422)->assertJsonPath('code', 'ITEM_OUT_OF_STOCK');
        $this->add('lemon-cake', ['qty' => 1])->assertOk();
        $this->assertSame(1, OrderItem::where('order_id', $this->orderId)->count());
    }

    public function test_fractional_quantity_needs_F_EFA(): void
    {
        $this->tab();
        $this->add('smoked-brisket', ['qty' => 1.5])->assertStatus(403);

        $this->staff('James')->permissions()->attach('F_EFA');
        $this->add('smoked-brisket', ['qty' => 1.5])->assertOk()->assertJsonPath('order.items.0.line_total', '27.00');
        $this->add('smoked-brisket', ['qty' => 0])->assertStatus(422)->assertJsonPath('code', 'BAD_QUANTITY');
    }

    public function test_the_line_keeps_its_price_when_the_catalog_changes(): void
    {
        $this->tab();
        $this->add('margherita-pizza')->assertOk();
        \App\Models\Catalog\ItemPrice::where('item_id', $this->h_id('margherita-pizza'))->update(['price' => 99]);

        $r = $this->getJson("/api/orders/{$this->orderId}")->assertOk();
        $this->assertSame('11.00', $r->json('order.items.0.unit_price'));
        $this->assertNotNull(OrderItem::where('order_id', $this->orderId)->value('price_list_id'));
    }

    public function test_update_move_comment_and_guest_rules(): void
    {
        $this->tab();
        $this->add('coleslaw')->assertOk();
        $line = $this->getJson("/api/orders/{$this->orderId}")->json('order.items.0.id');

        $this->send('PATCH', "/items/$line", ['qty' => 3])->assertOk()->assertJsonPath('order.items.0.line_total', '6.00');
        $this->send('PATCH', "/items/$line", ['guest' => 2])->assertStatus(422)->assertJsonPath('code', 'BAD_GUEST');
        $this->send('POST', '/guests')->assertOk()->assertJsonPath('order.guest_count', 2);
        $this->send('PATCH', "/items/$line", ['guest' => 2])->assertOk()->assertJsonPath('order.items.0.guest', 2);
        $this->send('POST', '/comments', ['text' => 'no mustard', 'guest' => 2])->assertOk()->assertJsonPath('order.items.1.is_comment', true);
        $this->assertSame('6.00', $this->getJson("/api/orders/{$this->orderId}/totals")->json('totals.total')); // comments are free
    }

    public function test_unknown_order_and_foreign_line_are_404(): void
    {
        $this->tab();
        $this->getJson('/api/orders/999999')->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->send('PATCH', '/items/999999', ['qty' => 2])->assertStatus(404);
    }

    // ------------------------------------------------------------- ownership

    public function test_only_the_owner_or_F_AOT_may_edit(): void
    {
        $this->tab('James');
        $this->signIn('Lily');
        $this->add('coleslaw')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->signIn('Kerry'); // manager bundle has F_AOT
        $this->add('coleslaw')->assertOk();

        $view = $this->signIn('Lily')->getJson("/api/orders/{$this->orderId}")->assertOk();
        $this->assertFalse($view->json('order.can_edit'));
    }

    // ------------------------------------------------ concurrency / retries

    public function test_a_stale_revision_is_a_conflict_not_an_overwrite(): void
    {
        $this->tab();
        $stale = $this->rev;
        $this->add('coleslaw')->assertOk();

        $r = $this->json('POST', "/api/orders/{$this->orderId}/items", ['item_id' => $this->h_id('craft-ale'), 'revision' => $stale])
            ->assertStatus(409)->assertJsonPath('code', 'REVISION_CONFLICT');
        $this->assertCount(1, $r->json('order.items'));   // the current order comes back so the screen can refresh
        $this->assertSame(1, OrderItem::where('order_id', $this->orderId)->count());
    }

    public function test_a_missing_revision_is_rejected(): void
    {
        $this->tab();
        $this->postJson("/api/orders/{$this->orderId}/items", ['item_id' => $this->h_id('coleslaw')])->assertStatus(422);
    }

    public function test_retrying_with_the_same_idempotency_key_adds_one_line(): void
    {
        $this->tab();
        $key = ['Idempotency-Key' => 'retry-key-0001'];
        $body = ['item_id' => $this->h_id('coleslaw'), 'revision' => $this->rev];

        $first = $this->json('POST', "/api/orders/{$this->orderId}/items", $body, $key)->assertOk();
        $again = $this->json('POST', "/api/orders/{$this->orderId}/items", $body, $key)->assertOk()->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame($first->json('order.revision'), $again->json('order.revision'));
        $this->assertSame(1, OrderItem::where('order_id', $this->orderId)->count());
    }

    public function test_a_key_reused_for_a_different_request_is_refused(): void
    {
        $this->tab();
        $key = ['Idempotency-Key' => 'reuse-key-0001'];
        $this->json('POST', "/api/orders/{$this->orderId}/items", ['item_id' => $this->h_id('coleslaw'), 'revision' => $this->rev], $key)->assertOk();
        $this->json('POST', "/api/orders/{$this->orderId}/items", ['item_id' => $this->h_id('craft-ale'), 'revision' => $this->rev + 1], $key)
            ->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    }

    public function test_a_failed_request_does_not_burn_its_key(): void
    {
        $this->tab();
        $key = ['Idempotency-Key' => 'fail-then-fix-01'];
        OutOfStock::create(['item_id' => $this->h_id('lemon-cake'), 'balance' => null]);
        $this->json('POST', "/api/orders/{$this->orderId}/items", ['item_id' => $this->h_id('lemon-cake'), 'revision' => $this->rev], $key)->assertStatus(422);

        OutOfStock::query()->delete();
        $this->json('POST', "/api/orders/{$this->orderId}/items", ['item_id' => $this->h_id('lemon-cake'), 'revision' => $this->rev], $key)->assertOk();
    }

    public function test_the_client_key_alone_also_prevents_a_duplicate_line(): void
    {
        $this->tab();
        $this->add('coleslaw', ['client_key' => 'line-abc-0001'])->assertOk();
        $this->add('coleslaw', ['client_key' => 'line-abc-0001'])->assertOk();
        $this->assertSame(1, OrderItem::where('order_id', $this->orderId)->count());
    }

    public function test_opening_a_table_twice_with_one_key_makes_one_order(): void
    {
        $table = RestaurantTable::where('label', '2')->firstOrFail();
        $h = ['Idempotency-Key' => 'open-table-0001'];
        $a = $this->signIn('James')->postJson('/api/orders/open', ['table_id' => $table->id], $h)->assertOk()->json('order_id');
        $b = $this->postJson('/api/orders/open', ['table_id' => $table->id], $h)->assertOk()->json('order_id');

        $this->assertSame($a, $b);
        $this->assertSame(1, Order::where('table_id', $table->id)->count());
    }

    public function test_one_live_order_per_table_is_a_database_rule(): void
    {
        $this->seed(\Database\Seeders\DemoOrderSeeder::class);
        $table = RestaurantTable::where('label', '3')->firstOrFail(); // already taken by the seeder
        $second = Order::create(['order_type' => 'table', 'table_id' => $table->id, 'waiter_id' => $this->staff('James')->id]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        \Illuminate\Support\Facades\DB::table('order_tables')->insert(['order_id' => $second->id, 'table_id' => $table->id, 'is_primary' => true, 'active_key' => $table->id]);   // the rule lives on order_tables.active_key
    }

    // ------------------------------------------------------ kitchen / delete

    public function test_fire_sends_new_lines_and_queues_an_honest_print_job(): void
    {
        $this->tab();
        $this->add('margherita-pizza', ['modifier_option_ids' => [$this->optionId('Basil')]])->assertOk();
        $this->send('POST', '/comments', ['text' => 'well done'])->assertOk();

        $r = $this->send('POST', '/fire')->assertOk();
        $this->assertSame('pending', $r->json('print_job.status'));   // nothing confirms a print yet, so never "printed"
        $this->assertSame(['queued', 'queued'], array_column($r->json('order.items'), 'state'));
        $this->assertNotNull($r->json('order.items.0.sent_at'));

        $job = PrintJob::firstOrFail();
        $this->assertSame('kitchen', $job->kind);
        $this->assertSame('Margherita Pizza', $job->payload['lines'][0]['name']);
        $this->assertSame(['Basil'], $job->payload['lines'][0]['modifiers']);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'kitchen_fired', 'order_id' => $this->orderId]);

        $this->send('POST', '/fire')->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_SEND');
    }

    public function test_sent_lines_are_locked_and_deleting_them_needs_F_DP_and_a_reason(): void
    {
        $this->tab('James');
        $this->add('coleslaw')->assertOk();
        $this->send('POST', '/fire')->assertOk();
        $line = $this->getJson("/api/orders/{$this->orderId}")->json('order.items.0.id');

        $this->send('PATCH', "/items/$line", ['qty' => 2])->assertStatus(409)->assertJsonPath('code', 'ITEM_LOCKED');
        $this->send('DELETE', "/items/$line", ['reason' => 'guest changed mind'])->assertStatus(403);

        $this->signIn('Kerry'); // F_DP
        $this->send('DELETE', "/items/$line")->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->send('DELETE', "/items/$line", ['reason' => 'guest changed mind'])->assertOk()->assertJsonCount(0, 'order.items');

        $this->assertNotNull(OrderItem::withTrashed()->find($line)->deleted_at);   // soft delete: the row stays
        $log = AuditLog::where('event_type', 'item_deleted_post_print')->firstOrFail();
        $this->assertSame('guest changed mind', $log->reason);
        $this->assertSame($this->staff('Kerry')->id, $log->actor_staff_id);
    }

    public function test_deleting_an_unsent_line_is_free_but_still_audited(): void
    {
        $this->tab();
        $this->add('coleslaw')->assertOk();
        $line = $this->getJson("/api/orders/{$this->orderId}")->json('order.items.0.id');
        $this->send('DELETE', "/items/$line")->assertOk();
        $this->assertDatabaseHas('audit_log', ['event_type' => 'item_deleted', 'order_id' => $this->orderId]);
        $this->assertDatabaseMissing('audit_log', ['event_type' => 'item_deleted_post_print']);
    }

    public function test_top_priority_toggles_and_is_audited(): void
    {
        $this->tab();
        $this->send('POST', '/priority', ['top_priority' => true])->assertOk()->assertJsonPath('order.top_priority', true);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'order_priority_changed', 'order_id' => $this->orderId]);
    }

    // ---------------------------------------------------- hold / quick receipt

    public function test_tabs_can_be_held_and_resumed_but_not_edited_while_held(): void
    {
        $this->tab();
        $this->add('coleslaw')->assertOk();
        $this->send('POST', '/hold')->assertOk()->assertJsonPath('order.status', 'held');

        $this->add('craft-ale')->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_EDITABLE');
        $list = collect($this->getJson('/api/tabs/list')->json('waiters'))->firstWhere('name', 'James');
        $held = collect($list['tabs'])->firstWhere('tab_name', \App\Models\Order::orderByDesc('id')->value('tab_name'));
        $this->assertSame('held', $held['status']);

        $this->send('POST', '/resume')->assertOk()->assertJsonPath('order.status', 'open');
        $this->add('craft-ale')->assertOk();
        $this->send('POST', '/resume')->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_HELD');
    }

    public function test_table_orders_cannot_be_held(): void
    {
        $table = RestaurantTable::where('label', '1')->firstOrFail();
        $this->orderId = $this->signIn('James')->postJson('/api/orders/open', ['table_id' => $table->id])->assertOk()->json('order_id');
        $this->rev = Order::find($this->orderId)->revision;

        $this->send('POST', '/hold')->assertStatus(422)->assertJsonPath('code', 'HOLD_NOT_ALLOWED');
    }

    public function test_quick_receipt_is_capability_gated(): void
    {
        $this->signIn('James')->postJson('/api/orders/quick')->assertStatus(403);

        $id = $this->signIn('Kerry')->postJson('/api/orders/quick')->assertOk()->json('order_id');
        $order = Order::findOrFail($id);
        $this->assertSame(['quick_service', null, 1], [$order->order_type, $order->table_id, $order->guest_count]);
        $this->assertCount(1, $order->guests);
    }

    // ----------------------------------------------------------- floor plan

    public function test_open_creates_guest_rows_and_a_table_link(): void
    {
        $table = RestaurantTable::where('label', '1')->firstOrFail();
        $id = $this->signIn('James')->postJson('/api/orders/open', ['table_id' => $table->id, 'guest_count' => 3])->assertOk()->json('order_id');

        $order = $this->getJson("/api/orders/$id")->assertOk()->json('order');
        $this->assertSame([1, 2, 3], array_column($order['guests'], 'n'));
        $this->assertSame('1', $order['table']['label']);
        $this->assertDatabaseHas('order_tables', ['order_id' => $id, 'table_id' => $table->id]);
    }

    public function test_sections_can_set_their_own_problem_thresholds(): void
    {
        $this->seed(\Database\Seeders\DemoOrderSeeder::class);
        $table = RestaurantTable::where('label', '3')->firstOrFail();   // seeded order, open 5 minutes
        $this->signIn('James');
        $before = $this->tableStatus('3');
        $this->assertSame('occupied', $before);

        Section::where('id', $table->section_id)->update(['flag_minutes' => 4, 'urgent_minutes' => 60]);
        $this->assertSame('flagged', $this->tableStatus('3'));

        $entry = $this->tableEntry('3');
        $this->assertStringContainsString('Open for', $entry['order']['issues'][0]);
    }

    public function test_floor_plan_reports_unsent_items_and_top_priority_as_issues(): void
    {
        $table = RestaurantTable::where('label', '1')->firstOrFail();
        $this->orderId = $this->signIn('James')->postJson('/api/orders/open', ['table_id' => $table->id])->assertOk()->json('order_id');
        $this->rev = Order::find($this->orderId)->revision;
        $this->add('coleslaw')->assertOk();
        $this->send('POST', '/priority', ['top_priority' => true])->assertOk();

        $issues = $this->tableEntry('1')['order']['issues'];
        $this->assertContains('1 item not yet sent to the kitchen.', $issues);
        $this->assertContains('Marked Top Priority for the kitchen.', $issues);
    }

    private function tableEntry(string $label): array
    {
        $sections = $this->getJson('/api/tables/floorplan')->assertOk()->json('sections');

        return collect($sections)->pluck('tables')->flatten(1)->firstWhere('label', $label);
    }

    private function tableStatus(string $label): string
    {
        return $this->tableEntry($label)['status'];
    }
}
