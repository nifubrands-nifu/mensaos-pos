<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\GuestBill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\RestaurantTable;
use App\Models\Staff;

/** Phase 6: splitting, dividing, guests, guest bills, deletion rules, transfers, merges, grouped tables. */
class GuestsTransfersTest extends PosApiTestCase
{
    private function sku(string $sku): int
    {
        return Item::where('sku', $sku)->firstOrFail()->id;
    }

    /** Sends a change as whoever is signed in, using the order's current revision. */
    private function h_call(int $orderId, string $method, string $path, array $body = [])
    {
        return $this->json($method, "/api/orders/$orderId$path", $body + ['revision' => Order::findOrFail($orderId)->revision]);
    }

    private function tab(string $as = 'Kerry', int $guests = 1, string $name = ''): int
    {
        $name = $name !== '' ? $name : $this->tabName();
        $id = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $name, 'guest_count' => $guests])->assertOk()->json('order_id');

        return $id;
    }

    private function tableOrder(string $as = 'Kerry', int $table = 0, array $more = []): int
    {
        $ids = RestaurantTable::orderBy('id')->pluck('id')->all();
        $body = ['table_id' => $ids[$table], 'guest_count' => 2];
        $more && $body['table_ids'] = array_map(fn ($i) => $ids[$i], $more);

        return $this->signIn($as)->postJson('/api/orders/open', $body)->assertOk()->json('order_id');
    }

    private function tableId(int $n): int
    {
        return RestaurantTable::orderBy('id')->pluck('id')->all()[$n];
    }

    private function add(int $order, string $sku, array $extra = [])
    {
        return $this->h_call($order, 'POST', '/items', ['item_id' => $this->sku($sku)] + $extra);
    }

    private function lineId(int $order, string $name, int $nth = 0): int
    {
        return OrderItem::where('order_id', $order)->where('name', $name)->where('is_modifier', false)->orderBy('id')->get()->values()->get($nth, fn () => OrderItem::where('order_id', $order)->where('name', $name)->where('is_modifier', false)->orderByDesc('id')->firstOrFail())->id;
    }

    // ------------------------------------------------------------ splitting a serving

    public function test_equal_split_among_guests_keeps_the_total_quantity(): void
    {
        $o = $this->tab('Kerry', 3);
        $this->add($o, 'lemon-cake')->assertOk();
        $line = $this->lineId($o, 'Lemon Cake');
        $r = $this->h_call($o, 'POST', "/items/$line/split", ['mode' => 'guests'])->assertOk();

        $frags = OrderItem::where('order_id', $o)->where('is_modifier', false)->orderBy('guest_number')->get();
        $this->assertSame([1, 2, 3], $frags->pluck('guest_number')->all());
        $this->assertSame([0.333, 0.333, 0.334], $frags->pluck('qty')->all());
        $this->assertSame(1.0, round($frags->sum('qty'), 3));
        $this->assertCount(3, $r->json('split.fragments'));
    }

    public function test_split_divisor_unequal_and_limits(): void
    {
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'lemon-cake', ['qty' => 2])->assertOk();
        $line = $this->lineId($o, 'Lemon Cake');

        $this->h_call($o, 'POST', "/items/$line/split", ['mode' => 'parts', 'divisor' => 1])->assertStatus(422)->assertJsonPath('code', 'SPLIT_BAD_DIVISOR');
        $this->h_call($o, 'POST', "/items/$line/split", ['mode' => 'unequal', 'first_part' => 2])->assertStatus(422)->assertJsonPath('code', 'SPLIT_BAD_PART');
        $this->h_call($o, 'POST', "/items/$line/split", ['mode' => 'unequal', 'first_part' => 0.5])->assertOk();
        $this->assertSame([0.5, 1.5], OrderItem::where('order_id', $o)->where('is_modifier', false)->orderBy('id')->pluck('qty')->all());
        $this->assertSame([1, 1], OrderItem::where('order_id', $o)->where('is_modifier', false)->orderBy('id')->pluck('guest_number')->all());
    }

    public function test_smallest_portion_is_one_thousandth(): void
    {
        $this->staff('Kerry')->permissions()->attach('F_EFA');
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'lemon-cake', ['qty' => 0.001])->assertOk();
        $this->h_call($o, 'POST', '/items/'.$this->lineId($o, 'Lemon Cake').'/split', ['mode' => 'guests'])->assertStatus(422)->assertJsonPath('code', 'SPLIT_TOO_SMALL');
    }

    public function test_split_shares_modifiers_across_fragments(): void
    {
        $o = $this->tab('Kerry', 2);
        $opt = \App\Models\Catalog\ModifierOption::where('name', 'Beef patty')->firstOrFail()->id;
        $this->add($o, 'classic-burger', ['qty' => 2, 'modifiers' => [['option_id' => $opt, 'qty' => 2]]])->assertOk();
        $this->h_call($o, 'POST', '/items/'.$this->lineId($o, 'Classic Burger').'/split', ['mode' => 'guests'])->assertOk();

        $heads = OrderItem::where('order_id', $o)->where('is_modifier', false)->get();
        $this->assertCount(2, $heads);
        foreach ($heads as $h) {
            $mods = OrderItem::where('parent_id', $h->id)->get();
            $this->assertCount(1, $mods);
            $this->assertSame(2.0, $mods[0]->qty);
            $this->assertSame($h->guest_number, $mods[0]->guest_number);
        }
        $totals = $this->getJson("/api/orders/$o/totals")->json('totals.total');
        $this->assertSame('29.00', $totals);   // (12 + 2.50) x 2, unchanged by the split
    }

    public function test_half_and_half_and_quick_receipt_cannot_be_split(): void
    {
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'margherita-pizza', ['split_item_id' => $this->sku('pepperoni-pizza')])->assertOk();
        $this->h_call($o, 'POST', '/items/'.$this->lineId($o, '½ Margherita Pizza + ½ Pepperoni Pizza').'/split', ['mode' => 'guests'])
            ->assertStatus(422)->assertJsonPath('code', 'SPLIT_NOT_ALLOWED');

        $q = $this->postJson('/api/orders/quick')->assertOk()->json('order_id');
        $this->add($q, 'lemon-cake')->assertOk();
        $this->h_call($q, 'POST', '/items/'.$this->lineId($q, 'Lemon Cake').'/split', ['mode' => 'parts', 'divisor' => 2])
            ->assertStatus(422)->assertJsonPath('code', 'CAPABILITY_UNAVAILABLE');
        $this->h_call($q, 'POST', '/comments', ['text' => 'x'])->assertStatus(422)->assertJsonPath('code', 'CAPABILITY_UNAVAILABLE');
    }

    // ------------------------------------------------------------ dividing

    public function test_divide_moves_portions_and_caps_bulk_moves_visibly(): void
    {
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'lemon-cake', ['qty' => 3])->assertOk();
        $this->add($o, 'craft-ale', ['qty' => 2])->assertOk();
        $cake = $this->lineId($o, 'Lemon Cake');
        $ale = $this->lineId($o, 'Craft Ale');

        $this->h_call($o, 'POST', '/divide', ['to_guest' => 2, 'moves' => [['line_id' => $cake, 'qty' => 1]]])->assertOk();
        $this->assertSame([2.0, 1.0], [OrderItem::find($cake)->qty, (float) OrderItem::where('order_id', $o)->where('guest_number', 2)->value('qty')]);

        $r = $this->h_call($o, 'POST', '/divide', ['to_guest' => 2, 'line_ids' => [$cake, $ale], 'each' => 5])->assertOk();
        $this->assertTrue($r->json('divide.capped'));
        $this->assertSame(2.0, $r->json('divide.moved_each'));   // the smallest quantity among the selection
        $this->assertSame(0, OrderItem::where('order_id', $o)->where('guest_number', 1)->where('is_modifier', false)->count());
    }

    public function test_sent_items_can_still_move_between_guests_and_keep_their_stock(): void
    {
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'classic-burger', ['qty' => 2])->assertOk();
        $this->h_call($o, 'POST', '/fire')->assertOk();
        $line = $this->lineId($o, 'Classic Burger');
        $this->h_call($o, 'POST', '/divide', ['to_guest' => 2, 'moves' => [['line_id' => $line, 'qty' => 1]]])->assertOk();

        $bun = \App\Models\Catalog\Ingredient::where('code', 'bun')->value('id');
        $perLine = \App\Models\StockMovement::where('ingredient_id', $bun)->orderBy('order_item_id')->pluck('qty', 'order_item_id')->map(fn ($q) => (float) $q)->all();
        $this->assertSame(-2.0, round(array_sum($perLine), 4));
        $this->assertCount(2, $perLine);
        $this->assertSame(-1.0, $perLine[$line]);
    }

    // ------------------------------------------------------------ guests

    public function test_guest_count_needs_F_CGC_or_a_confirming_pin(): void
    {
        $o = $this->tab('James', 2);
        $r = $this->h_call($o, 'POST', '/guest-count', ['count' => 4])->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->assertSame(['F_CGC'], $r->json('required'));
        $this->h_call($o, 'POST', '/guest-count', ['count' => 4, 'authorizer_pin' => '9999'])->assertStatus(403)->assertJsonPath('code', 'AUTH_INVALID');
        $this->h_call($o, 'POST', '/guest-count', ['count' => 4, 'authorizer_pin' => '1234'])->assertOk()->assertJsonPath('order.guest_count', 4);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'guest_count_changed', 'order_id' => $o, 'authorizing_staff_id' => $this->staff('Kerry')->id]);
    }

    public function test_guest_count_cannot_drop_below_guests_with_items(): void
    {
        $o = $this->tab('Kerry', 3);
        $this->add($o, 'lemon-cake', ['guest' => 3])->assertOk();
        $this->h_call($o, 'POST', '/guest-count', ['count' => 2])->assertStatus(422)->assertJsonPath('code', 'GUEST_HAS_ITEMS');
        $this->h_call($o, 'POST', '/guest-count', ['count' => 4])->assertOk();
        $this->h_call($o, 'POST', '/guest-count', ['count' => 3])->assertOk()->assertJsonPath('order.guest_count', 3);
    }

    public function test_deleting_a_guest_transfers_or_discards_and_fixes_the_count(): void
    {
        $o = $this->tab('Kerry', 3);
        $this->add($o, 'lemon-cake', ['guest' => 2])->assertOk();
        $this->h_call($o, 'DELETE', '/guests/2', ['mode' => 'transfer'])->assertOk()->assertJsonPath('order.guest_count', 2);
        $this->assertSame(1, OrderItem::where('order_id', $o)->where('is_modifier', false)->value('guest_number'));

        $this->add($o, 'craft-ale', ['guest' => 3])->assertOk();
        $this->h_call($o, 'DELETE', '/guests/3', ['mode' => 'delete'])->assertOk()->assertJsonPath('order.guest_count', 1);
        $this->assertSame(0, OrderItem::where('order_id', $o)->where('name', 'Craft Ale')->count());
        $this->h_call($o, 'DELETE', '/guests/1', ['mode' => 'delete'])->assertStatus(422);   // the last guest stays
    }

    public function test_guests_can_be_switched_off(): void
    {
        config(['pos.show_guests' => false]);
        $o = $this->tab('Kerry', 1);
        $this->h_call($o, 'POST', '/guests')->assertStatus(422)->assertJsonPath('code', 'GUESTS_DISABLED');
        $this->h_call($o, 'POST', '/guest-count', ['count' => 2])->assertStatus(422)->assertJsonPath('code', 'GUESTS_DISABLED');
    }

    // ------------------------------------------------------------ guest bills

    public function test_guest_bill_freezes_the_order_until_voided_with_F_CCB(): void
    {
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'lemon-cake')->assertOk();
        $r = $this->h_call($o, 'POST', '/guest-bill', ['guests' => [1]])->assertOk();
        $this->assertSame('guest_bill_printed', $r->json('order.status'));
        $this->assertSame('6.00', $r->json('bill.total'));
        $this->assertSame('queued', OrderItem::where('order_id', $o)->value('status'));   // the bill also sent the kitchen copy
        $this->assertSame('pending', $r->json('print_job.status'));

        $this->add($o, 'craft-ale')->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_EDITABLE');
        $this->h_call($o, 'POST', '/adjustments', ['discount_pct' => 5, 'surcharge_pct' => 0])->assertStatus(409);
        $this->h_call($o, 'DELETE', '/items/'.$this->lineId($o, 'Lemon Cake'), ['reason' => 'nope'])->assertStatus(409);
        $this->h_call($o, 'POST', '/guest-bill', ['guests' => [1]])->assertStatus(409)->assertJsonPath('code', 'GUEST_ALREADY_BILLED');

        // A server cannot void; a manager's PIN can, with a reason.
        $this->signIn('James')->postJson("/api/orders/$o/guest-bill/void", ['revision' => Order::find($o)->revision, 'reason' => 'oops'])->assertStatus(403);
        $this->signIn('Kerry');
        $this->h_call($o, 'POST', '/guest-bill/void', ['reason' => 'guest changed their mind'])->assertOk();   // Kerry holds F_CCB
    }

    public function test_voiding_needs_a_reason_and_restores_editing(): void
    {
        $o = $this->tab('Kerry', 1);
        $this->add($o, 'lemon-cake')->assertOk();
        $this->h_call($o, 'POST', '/guest-bill')->assertOk();
        $this->h_call($o, 'POST', '/guest-bill/void', ['reason' => 'ab'])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->h_call($o, 'POST', '/guest-bill/void', ['reason' => 'guest changed order'])->assertOk()->assertJsonPath('order.status', 'open');
        $this->assertSame(0, GuestBill::where('order_id', $o)->where('status', 'active')->count());
        $this->add($o, 'craft-ale')->assertOk();
        $this->assertDatabaseHas('audit_log', ['event_type' => 'guest_bill_voided', 'order_id' => $o]);
    }

    public function test_separate_guest_bills_add_up_to_the_order_total_to_the_cent(): void
    {
        $o = $this->tab('Kerry', 3);
        $this->add($o, 'lemon-cake', ['guest' => 1])->assertOk();
        $this->add($o, 'berry-wine', ['guest' => 2])->assertOk();
        $this->add($o, 'craft-ale', ['guest' => 3, 'qty' => 3])->assertOk();
        $this->h_call($o, 'POST', '/adjustments', ['discount_pct' => 33.33, 'surcharge_pct' => 7.5])->assertOk();
        config(['pos.tax_rate' => 20, 'pos.tax_inclusive' => false]);

        $whole = $this->getJson("/api/orders/$o/totals")->json('totals');
        $this->h_call($o, 'POST', '/guest-bill', ['guests' => [1]])->assertOk();
        $this->h_call($o, 'POST', '/guest-bill', ['guests' => [2]])->assertOk();
        $this->h_call($o, 'POST', '/guest-bill', ['guests' => [3]])->assertOk();

        $bills = GuestBill::where('order_id', $o)->get();
        foreach (['subtotal', 'discount', 'surcharge', 'tax', 'total'] as $k) {
            $this->assertSame($whole[$k], number_format((float) $bills->sum($k), 2, '.', ''), $k);
        }
    }

    public function test_one_guests_bill_can_move_them_to_their_own_order(): void
    {
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'lemon-cake', ['guest' => 1])->assertOk();
        $this->add($o, 'craft-ale', ['guest' => 2])->assertOk();
        $r = $this->h_call($o, 'POST', '/guest-bill', ['guests' => [2], 'isolate' => true])->assertOk();

        $new = $r->json('order_id');
        $this->assertNotNull($new);
        $this->assertNotSame($o, $new);
        $this->assertSame('guest_bill_printed', Order::find($new)->status);
        $this->assertSame('4.00', $r->json('bill.total'));
        $this->assertSame('open', Order::find($o)->status);       // the rest of the table is untouched
        $this->assertSame(['Lemon Cake'], OrderItem::where('order_id', $o)->where('is_modifier', false)->pluck('name')->all());
        $this->assertSame($o, Order::find($new)->split_from_order_id);
    }

    // ------------------------------------------------------------ deleting sent items

    public function test_deleting_a_sent_item_records_reason_cost_and_cancels_the_ticket(): void
    {
        $o = $this->tab('Kerry', 1);
        $this->add($o, 'classic-burger')->assertOk();
        $this->h_call($o, 'POST', '/fire')->assertOk();
        $line = $this->lineId($o, 'Classic Burger');

        $this->h_call($o, 'DELETE', "/items/$line", ['reason_code' => 'quality'])->assertStatus(422)->assertJsonPath('code', 'COMMENT_REQUIRED');
        $this->h_call($o, 'DELETE', "/items/$line", ['reason_code' => 'quality', 'comment' => 'cold'])->assertStatus(422)->assertJsonPath('code', 'WRITE_OFF_REQUIRED');
        $this->h_call($o, 'DELETE', "/items/$line", ['reason_code' => 'mistake', 'write_off' => ['type' => 'waiter']])->assertOk();   // not a write-off reason

        $row = OrderItem::withTrashed()->find($line);
        $this->assertSame('mistake', $row->delete_reason_code);
        $this->assertNotNull($row->deleted_at);
        $this->assertSame($this->staff('Kerry')->id, (int) $row->deleted_by_staff_id);
        $this->assertSame(1, PrintJob::where('order_id', $o)->where('kind', 'kitchen_cancel')->count());
        $bun = \App\Models\Catalog\Ingredient::where('code', 'bun')->value('id');
        $this->assertSame(0.0, round((float) \App\Models\StockMovement::where('ingredient_id', $bun)->sum('qty'), 4));   // queued: stock came back

        // A waste reason keeps stock written off and records who pays.
        $this->add($o, 'classic-burger')->assertOk();
        $this->h_call($o, 'POST', '/fire')->assertOk();
        $l2 = $this->lineId($o, 'Classic Burger', 1);
        $waiter = $this->staff('Kerry')->id;
        $this->h_call($o, 'DELETE', "/items/$l2", ['reason_code' => 'spoiled', 'write_off' => ['type' => 'employee', 'staff_id' => $this->staff('James')->id]])->assertOk();
        $r2 = OrderItem::withTrashed()->find($l2);
        $this->assertSame(['employee', $this->staff('James')->id], [$r2->write_off_type, (int) $r2->cost_bearer_staff_id]);
        $this->assertSame(-1.0, round((float) \App\Models\StockMovement::where('ingredient_id', $bun)->sum('qty'), 4));
        $this->assertSame('waste', \App\Models\StockMovement::where('order_item_id', $l2)->value('reason'));
        $this->assertNotSame(0, $waiter);
    }

    public function test_a_server_needs_a_managers_pin_to_delete_a_sent_item(): void
    {
        $o = $this->tab('James', 1);
        $this->add($o, 'lemon-cake')->assertOk();
        $this->h_call($o, 'POST', '/fire')->assertOk();
        $line = $this->lineId($o, 'Lemon Cake');
        $this->h_call($o, 'DELETE', "/items/$line", ['reason_code' => 'mistake'])->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->h_call($o, 'DELETE', "/items/$line", ['reason_code' => 'mistake', 'authorizer_pin' => '1234'])->assertOk();
        $this->assertSame($this->staff('Kerry')->id, (int) OrderItem::withTrashed()->find($line)->delete_authorized_by_staff_id);
    }

    // ------------------------------------------------------------ transfers

    public function test_waiter_transfer_needs_F_COW_and_an_eligible_target(): void
    {
        $o = $this->tab('James', 1);
        $eugene = $this->staff('Eugene')->id;
        $this->h_call($o, 'POST', '/transfer/waiter', ['waiter_id' => $eugene])->assertStatus(403)->assertJsonPath('required.0', 'F_COW');
        $this->h_call($o, 'POST', '/transfer/waiter', ['waiter_id' => $eugene, 'authorizer_pin' => '1234'])->assertOk();
        $this->assertSame($eugene, (int) Order::find($o)->waiter_id);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'order_transferred', 'order_id' => $o, 'authorizing_staff_id' => $this->staff('Kerry')->id]);

        $this->staff('Lily')->permissions()->detach('F_CHO');
        $o2 = $this->tab('Kerry', 1);
        $this->h_call($o2, 'POST', '/transfer/waiter', ['waiter_id' => $this->staff('Lily')->id])->assertStatus(422)->assertJsonPath('code', 'WAITER_NOT_ELIGIBLE');
    }

    public function test_table_transfer_frees_the_old_table_and_printed_items_need_F_CMP(): void
    {
        $o = $this->tableOrder('James', 0);
        $this->add($o, 'lemon-cake')->assertOk();
        $this->h_call($o, 'POST', '/transfer/table', ['table_id' => $this->tableId(1)])->assertOk();
        $this->assertSame($this->tableId(1), (int) Order::find($o)->table_id);
        $this->tableOrder('Kerry', 0);   // the old table is free again

        $this->signIn('James');
        $this->h_call($o, 'POST', '/fire')->assertOk();
        $this->h_call($o, 'POST', '/transfer/table', ['table_id' => $this->tableId(2)])->assertStatus(403)->assertJsonPath('required.0', 'F_CMP');
        $this->h_call($o, 'POST', '/transfer/table', ['table_id' => $this->tableId(2), 'authorizer_pin' => '1234'])->assertOk();

        $o3 = $this->tableOrder('Kerry', 3);
        $this->h_call($o3, 'POST', '/transfer/table', ['table_id' => $this->tableId(2)])->assertStatus(409)->assertJsonPath('code', 'TABLE_TAKEN');
    }

    public function test_table_and_waiter_together_need_F_COW_and_F_AOT(): void
    {
        $o = $this->tableOrder('James', 0);
        $r = $this->h_call($o, 'POST', '/transfer/table', ['table_id' => $this->tableId(1), 'waiter_id' => $this->staff('Eugene')->id])->assertStatus(403);
        $this->assertSame(['F_COW', 'F_AOT'], $r->json('required'));
        $this->h_call($o, 'POST', '/transfer/table', ['table_id' => $this->tableId(1), 'waiter_id' => $this->staff('Eugene')->id, 'authorizer_pin' => '1234'])->assertOk();
        $this->assertSame([$this->tableId(1), $this->staff('Eugene')->id], [(int) Order::find($o)->table_id, (int) Order::find($o)->waiter_id]);
    }

    public function test_grouped_tables_occupy_every_member_and_dissolve_on_a_single_move(): void
    {
        $o = $this->tableOrder('Kerry', 0, [1, 2]);
        $this->assertSame([$this->tableId(0), $this->tableId(1), $this->tableId(2)], \App\Services\Orders\OrderTables::ids(Order::find($o)));

        // Another order cannot take a member table.
        $this->signIn('Eugene')->postJson('/api/orders/open', ['table_id' => $this->tableId(1), 'guest_count' => 1])->assertStatus(409)->assertJsonPath('code', 'TABLE_TAKEN');

        // The floor plan shows the order on every member.
        $plan = collect($this->getJson('/api/tables/floorplan')->json('sections'))->flatMap(fn ($s) => $s['tables'])->keyBy('id');
        $this->assertSame($o, $plan[$this->tableId(2)]['order']['id']);

        $this->signIn('Kerry');
        $this->h_call($o, 'POST', '/transfer/table', ['table_id' => $this->tableId(1)])->assertStatus(422)->assertJsonPath('code', 'TRANSFER_WITHIN_GROUP');
        $this->h_call($o, 'POST', '/transfer/table', ['table_id' => $this->tableId(5)])->assertOk();
        $this->assertSame([$this->tableId(5)], \App\Services\Orders\OrderTables::ids(Order::find($o)));
        $this->tableOrder('Eugene', 1);   // released
    }

    public function test_closing_releases_every_grouped_table(): void
    {
        $o = $this->tableOrder('Kerry', 0, [1]);
        $this->postJson('/api/orders/close', ['order_id' => $o, 'revision' => Order::find($o)->revision])->assertOk();
        $this->tableOrder('Kerry', 1);
    }

    public function test_tab_converts_to_table_and_back_keeping_the_order(): void
    {
        $o = $this->tab('Kerry', 1, 'bar');
        $this->add($o, 'lemon-cake')->assertOk();
        $this->h_call($o, 'POST', '/convert', ['to' => 'table', 'table_id' => $this->tableId(0)])->assertOk()->assertJsonPath('order.type', 'table');
        $this->assertSame(1, OrderItem::where('order_id', $o)->where('is_modifier', false)->count());
        $this->h_call($o, 'POST', '/convert', ['to' => 'tab', 'tab_name' => 'back to bar'])->assertOk()->assertJsonPath('order.type', 'tab');
        $this->tableOrder('Eugene', 0);   // the table was freed
    }

    public function test_items_move_to_a_new_order_for_another_waiter_with_the_right_permissions(): void
    {
        $o = $this->tab('James', 2);
        $this->add($o, 'lemon-cake', ['guest' => 1])->assertOk();
        $this->add($o, 'craft-ale', ['guest' => 2])->assertOk();
        $ale = $this->lineId($o, 'Craft Ale');

        $this->h_call($o, 'POST', '/transfer/items', ['line_ids' => [$ale]])->assertStatus(403)->assertJsonPath('required.0', 'F_OMO');
        $r = $this->h_call($o, 'POST', '/transfer/items', ['line_ids' => [$ale], 'to_waiter_id' => $this->staff('Eugene')->id, 'authorizer_pin' => '1234'])->assertOk();

        $new = Order::findOrFail($r->json('target_order_id'));
        $this->assertSame($this->staff('Eugene')->id, (int) $new->waiter_id);
        $this->assertSame($o, (int) $new->split_from_order_id);
        $this->assertSame(['Craft Ale'], OrderItem::where('order_id', $new->id)->where('is_modifier', false)->pluck('name')->all());
        $this->assertSame(['Lemon Cake'], OrderItem::where('order_id', $o)->where('is_modifier', false)->pluck('name')->all());
        $this->assertSame(1, $new->guest_count);
    }

    public function test_items_merge_into_an_existing_order_of_the_same_waiter(): void
    {
        $a = $this->tab('Kerry', 1, 'a');
        $b = $this->tab('Kerry', 1, 'b');
        $this->add($a, 'lemon-cake')->assertOk();
        $this->h_call($a, 'POST', '/transfer/items', ['line_ids' => [$this->lineId($a, 'Lemon Cake')], 'to_order_id' => $b])->assertOk();

        $this->assertSame(1, OrderItem::where('order_id', $b)->where('is_modifier', false)->count());
        $guest = \App\Models\OrderGuest::where('order_id', $b)->orderByDesc('sequence_no')->first();
        $this->assertStringContainsString("from order $a", $guest->display_name);
        $this->assertSame($a, (int) $guest->moved_from_order_id);
    }

    // ------------------------------------------------------------ merging

    public function test_merge_moves_guests_with_provenance_and_clears_discounts(): void
    {
        $src = $this->tableOrder('Kerry', 0);
        $dest = $this->tableOrder('Kerry', 1);
        $this->add($src, 'lemon-cake', ['guest' => 1])->assertOk();
        $this->add($dest, 'craft-ale')->assertOk();
        $this->h_call($src, 'POST', '/adjustments', ['discount_pct' => 10, 'surcharge_pct' => 0])->assertOk();
        $this->h_call($dest, 'POST', '/adjustments', ['discount_pct' => 5, 'surcharge_pct' => 2])->assertOk();

        $r = $this->h_call($src, 'POST', '/merge', ['dest_table_id' => $this->tableId(1)])->assertOk();
        $this->assertSame($dest, $r->json('target_order_id'));

        $d = Order::find($dest);
        $this->assertSame([0.0, 0.0], [$d->discount_pct, $d->surcharge_pct]);
        $this->assertSame(2, OrderItem::where('order_id', $dest)->where('is_modifier', false)->count());
        $labels = \App\Models\OrderGuest::where('order_id', $dest)->pluck('display_name')->filter()->all();
        $this->assertNotEmpty(array_filter($labels, fn ($l) => str_contains($l, "from order $src")));

        $s = Order::find($src);
        $this->assertSame(['cancelled', $dest], [$s->status, (int) $s->merged_into_order_id]);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'orders_merged', 'order_id' => $src]);
        $this->tableOrder('Kerry', 0);   // the source table is free
    }

    public function test_merge_of_sent_orders_needs_a_manager_and_is_blocked_by_a_printed_bill(): void
    {
        $a = $this->tab('James', 1, 'a');
        $b = $this->tab('James', 1, 'b');
        $this->add($a, 'lemon-cake')->assertOk();
        $this->h_call($a, 'POST', '/fire')->assertOk();

        $this->h_call($a, 'POST', '/merge', ['dest_order_id' => $b])->assertStatus(403)->assertJsonPath('required.0', 'ORDER_MERGE');
        $this->h_call($a, 'POST', '/merge', ['dest_order_id' => $b, 'authorizer_pin' => '2345'])->assertStatus(403)->assertJsonPath('code', 'AUTH_INVALID');   // another server's PIN is not enough
        $this->h_call($a, 'POST', '/merge', ['dest_order_id' => $b, 'authorizer_pin' => '1234'])->assertOk();
        $this->assertDatabaseHas('audit_log', ['event_type' => 'orders_merged', 'authorizing_staff_id' => $this->staff('Kerry')->id]);

        $c = $this->tab('Kerry', 1, 'c');
        $d = $this->tab('Kerry', 1, 'd');
        $this->add($c, 'lemon-cake')->assertOk();
        $this->h_call($c, 'POST', '/guest-bill')->assertOk();
        $this->h_call($c, 'POST', '/merge', ['dest_order_id' => $d])->assertStatus(409);   // the printed bill freezes the order, so it is refused either way
        $this->h_call($d, 'POST', '/merge', ['dest_order_id' => $c])->assertStatus(409);
    }

    public function test_combining_tables_is_its_own_right_and_a_manager_pin_can_cover_it(): void
    {
        $a = $this->tab('James', 1, 'a');
        $b = $this->tab('James', 1, 'b');
        $this->h_call($a, 'POST', '/merge', ['dest_order_id' => $b])->assertStatus(403)->assertJsonPath('required.0', 'ORDER_MERGE');
        $this->h_call($a, 'POST', '/merge', ['dest_order_id' => $b, 'authorizer_pin' => '1234'])->assertOk();
        $this->assertDatabaseHas('audit_log', ['event_type' => 'orders_merged', 'authorizing_staff_id' => $this->staff('Kerry')->id]);
        $this->assertContains('ORDER_MERGE', $this->staff('Kerry')->permissionCodes());
    }

    public function test_a_second_copy_of_a_receipt_needs_the_reprint_right(): void
    {
        $o = $this->tab('James', 1, 'r');
        $this->add($o, 'lemon-cake')->assertOk();
        $this->assertNotContains('BILL_REPRINT', $this->staff('James')->permissionCodes());
        $this->assertContains('BILL_REPRINT', $this->staff('Kerry')->permissionCodes());
        \App\Models\PrintJob::create(['order_id' => $o, 'kind' => 'receipt', 'status' => 'printed', 'payload' => []]);
        $this->signIn('James')->postJson("/api/orders/$o/print/receipt")->assertStatus(403)->assertJsonPath('required.0', 'BILL_REPRINT');
    }

    public function test_cannot_edit_or_move_into_another_waiters_order_without_F_AOT(): void
    {
        $mine = $this->tab('James', 1, 'mine');
        $theirs = $this->tab('Eugene', 1, 'theirs');
        $this->signIn('James');
        $this->add($mine, 'lemon-cake')->assertOk();
        $this->h_call($mine, 'POST', '/merge', ['dest_order_id' => $theirs])->assertStatus(403);
        $this->add($theirs, 'lemon-cake')->assertStatus(403);
        $this->assertNotEmpty($this->staff('James')->id);
    }

    public function test_transfer_targets_list_eligible_waiters_and_free_tables(): void
    {
        $o = $this->tableOrder('Kerry', 0);
        $t = $this->getJson("/api/orders/$o/transfer-targets")->assertOk();
        $this->assertContains('Eugene', array_column($t->json('waiters'), 'name'));
        $tables = collect($t->json('tables'))->keyBy('id');
        $this->assertTrue($tables[$this->tableId(1)]['free']);
        $this->assertFalse($tables[$this->tableId(0)]['free'] && ! $tables[$this->tableId(0)]['in_group']);
        $this->assertInstanceOf(Staff::class, $this->staff('Kerry'));
    }
}
