<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\RestaurantTable;
use Illuminate\Support\Facades\DB;

/** Phase 9b: reservations, delivery orders, guests and companies, team page and messages, sales figure, barcodes. */
class ServiceModulesTest extends PosApiTestCase
{
    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    private function grant(string $who, string $code): void
    {
        DB::table('staff_permissions')->insertOrIgnore(['staff_id' => $this->staff($who)->id, 'permission_code' => $code]);
    }

    // ------------------------------------------------------------ reservations

    private function booking(array $over = []): array
    {
        return $over + ['kind' => 'reservation', 'starts_at' => now()->addHours(3)->toDateTimeString(), 'guests' => 4, 'customer_name' => 'Araya', 'phone' => '0700', 'table_ids' => []];
    }

    public function test_a_booking_shows_a_status_the_server_derives_from_the_clock(): void
    {
        $this->h_call('POST', '/api/reservations', $this->booking(['starts_at' => now()->subMinutes(10)->toDateTimeString()]))->assertStatus(201)->assertJsonPath('reservation.late', true);
        $this->h_call('POST', '/api/reservations', $this->booking(['customer_name' => 'Soon', 'starts_at' => now()->addMinutes(45)->toDateTimeString()]));
        $this->h_call('POST', '/api/reservations', $this->booking(['customer_name' => 'Later', 'starts_at' => now()->addHours(5)->toDateTimeString()]));
        $list = collect($this->h_call('GET', '/api/reservations?days=2')->json('reservations'))->keyBy('customer');
        $this->assertStringStartsWith('Late for 10 min', $list['Araya']['status']);
        $this->assertSame('Time to set the table!', $list['Soon']['status']);
        $this->assertSame('Active', $list['Later']['status']);
    }

    public function test_two_bookings_cannot_hold_the_same_table_at_overlapping_times(): void
    {
        $t = RestaurantTable::value('id');
        $at = now()->addDay()->setTime(19, 0)->toDateTimeString();
        $this->h_call('POST', '/api/reservations', $this->booking(['table_ids' => [$t], 'starts_at' => $at]))->assertStatus(201);
        $this->h_call('POST', '/api/reservations', $this->booking(['customer_name' => 'Clash', 'table_ids' => [$t], 'starts_at' => now()->addDay()->setTime(20, 0)->toDateTimeString()]))
            ->assertStatus(409)->assertJsonPath('code', 'TABLE_BOOKED');
        $this->h_call('POST', '/api/reservations', $this->booking(['customer_name' => 'After', 'table_ids' => [$t], 'starts_at' => now()->addDay()->setTime(22, 0)->toDateTimeString()]))->assertStatus(201);
    }

    public function test_seating_opens_an_order_on_the_booked_table(): void
    {
        $t = RestaurantTable::value('id');
        $id = $this->h_call('POST', '/api/reservations', $this->booking(['table_ids' => [$t], 'starts_at' => now()->addMinutes(5)->toDateTimeString()]))->json('reservation.id');
        $r = $this->h_call('POST', "/api/reservations/$id/seat")->assertOk();
        $order = Order::findOrFail($r->json('order_id'));
        $this->assertSame($t, $order->table_id);
        $this->assertSame(4, (int) $order->guest_count);
        $this->h_call('POST', "/api/reservations/$id/seat")->assertStatus(409);
        $this->h_call('PUT', "/api/reservations/$id", ['guests' => 6])->assertStatus(409)->assertJsonPath('code', 'RESERVATION_LOCKED');
    }

    public function test_cancelling_a_prepaid_booking_needs_a_reason_and_it_leaves_the_list(): void
    {
        $id = $this->h_call('POST', '/api/reservations', $this->booking())->json('reservation.id');
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 50, 'method' => 'cash'])->assertStatus(201);
        $this->h_call('POST', "/api/reservations/$id/cancel", [])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->h_call('POST', "/api/reservations/$id/cancel", ['reason' => 'guest called'])->assertOk();
        $this->assertCount(0, $this->h_call('GET', '/api/reservations?days=2')->json('reservations'));
        $this->assertCount(1, $this->h_call('GET', '/api/reservations?all=1&days=2')->json('reservations'));
    }

    public function test_reservations_need_their_permission(): void
    {
        DB::table('staff_permissions')->where('staff_id', $this->staff('Lily')->id)->where('permission_code', 'RESERVATION_MANAGE')->delete();
        $this->h_call('GET', '/api/reservations', [], 'Lily')->assertStatus(403);
    }

    // ------------------------------------------------------------ delivery

    public function test_a_delivery_order_runs_new_dispatched_delivered_and_needs_sent_items(): void
    {
        $o = $this->h_call('POST', '/api/delivery', ['customer_name' => 'Joy', 'customer_phone' => '0711222333', 'address' => 'Kilimani Rd 5'], 'James')->assertStatus(201)->json('order_id');
        $order = Order::find($o);
        $this->assertSame('take_out', $order->order_type);
        $this->assertSame('delivery', $order->fulfilment);

        $courier = $this->staff('Eugene')->id;
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'dispatched', 'courier_staff_id' => $courier], 'James')->assertStatus(409)->assertJsonPath('code', 'UNSENT_ITEMS');

        $item = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => $item, 'revision' => Order::find($o)->revision], 'James')->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::find($o)->revision], 'James')->assertOk();
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'delivered'], 'James')->assertStatus(409);
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'dispatched'], 'James')->assertStatus(422)->assertJsonPath('code', 'COURIER_REQUIRED');
        // The food must be ready before the courier leaves; only a manager can override.
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'dispatched', 'courier_staff_id' => $courier], 'James')->assertStatus(409)->assertJsonPath('code', 'ITEMS_NOT_READY');
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'dispatched', 'courier_staff_id' => $courier, 'force' => true], 'James')->assertStatus(403);
        $this->assertSame('received', collect($this->h_call('GET', '/api/delivery', [], 'James')->json('orders'))->firstWhere('order_id', $o)['stage']);
        \App\Models\OrderItem::where('order_id', $o)->update(['status' => 'ready']);
        $this->assertSame('ready', collect($this->h_call('GET', '/api/delivery', [], 'James')->json('orders'))->firstWhere('order_id', $o)['stage']);
        $unpaid = collect($this->h_call('GET', '/api/delivery', [], 'James')->json('orders'))->firstWhere('order_id', $o);
        $this->assertFalse($unpaid['paid']);
        $this->assertGreaterThan(0, (float) $unpaid['balance']);
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'dispatched', 'courier_staff_id' => $courier], 'James')->assertOk();
        $this->assertSame(0, \App\Models\OrderItem::where('order_id', $o)->where('status', 'ready')->count());   // the food left with the rider
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'delivered'], 'James')->assertOk();

        $row = collect($this->h_call('GET', '/api/delivery', [], 'James')->json('orders'))->firstWhere('order_id', $o);
        $this->assertSame('delivered', $row['status']);
        $this->assertSame('delivered', $row['stage']);
        $this->assertSame('Eugene', $row['courier']);
        $this->assertNotNull($row['promised_at']);
    }

    public function test_a_collection_order_is_handed_over_only_when_ready_and_a_manager_can_force_a_late_one(): void
    {
        $o = $this->h_call('POST', '/api/takeout/create', ['customer_name' => 'Ann', 'customer_phone' => '0700000000', 'guest_count' => 1], 'James')->assertSuccessful()->json('order_id');
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'collected'], 'James')->assertStatus(409)->assertJsonPath('code', 'UNSENT_ITEMS');
        $item = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => $item, 'revision' => Order::find($o)->revision], 'James')->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::find($o)->revision], 'James')->assertOk();
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'collected'], 'James')->assertStatus(409)->assertJsonPath('code', 'ITEMS_NOT_READY');
        $row = collect($this->h_call('GET', '/api/delivery', [], 'James')->json('orders'))->firstWhere('order_id', $o);
        $this->assertSame('collection', $row['kind']);
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'collected', 'force' => true], 'Kerry')->assertOk()->assertJsonPath('stage', 'delivered');
        $this->assertNotNull(Order::find($o)->collected_at);
        $this->h_call('POST', "/api/delivery/$o/status", ['status' => 'collected'], 'James')->assertStatus(409)->assertJsonPath('code', 'ORDER_TERMINAL');
    }

    // ------------------------------------------------------------ guests and companies

    public function test_companies_and_guests_are_managed_by_managers_and_servers_can_only_read(): void
    {
        $c = $this->h_call('POST', '/api/companies', ['name' => 'Acme Ltd', 'email' => 'a@acme.test'])->assertStatus(201)->json('company.id');
        $this->h_call('POST', '/api/companies', ['name' => 'Acme Ltd'])->assertStatus(422);
        $this->h_call('POST', '/api/guests', ['name' => 'Wanjiru', 'phone' => '0722', 'card_number' => 'C-100', 'company_id' => $c, 'discount_percent' => 10])->assertStatus(201);
        $this->h_call('POST', '/api/guests', ['name' => 'Dup', 'card_number' => 'C-100'])->assertStatus(422);

        $list = $this->h_call('GET', '/api/guests?q=wanj', [], 'James')->assertOk();
        $this->assertSame('Acme Ltd', $list->json('guests.0.company'));
        $this->assertSame(1, $this->h_call('GET', '/api/companies', [], 'James')->json('companies.0.guests'));
        $this->h_call('POST', '/api/companies', ['name' => 'Nope'], 'James')->assertStatus(403);
    }

    // ------------------------------------------------------------ team

    public function test_messages_reach_only_their_recipient_and_track_read_state(): void
    {
        $this->h_call('POST', '/api/messages', ['to' => [$this->staff('James')->id], 'subject' => 'Shift', 'body' => 'Please cover table 4'])->assertStatus(201);
        $inbox = $this->h_call('GET', '/api/messages', [], 'James')->assertOk();
        $this->assertSame(1, $inbox->json('unread'));
        $id = $inbox->json('messages.0.id');
        $this->assertCount(0, $this->h_call('GET', '/api/messages', [], 'Eugene')->json('messages'));
        $this->h_call('POST', "/api/messages/$id/read", [], 'Eugene')->assertStatus(403);
        $this->h_call('POST', "/api/messages/$id/read", [], 'James')->assertOk();
        $this->assertSame(0, $this->h_call('GET', '/api/messages', [], 'James')->json('unread'));
        $this->assertSame('sent', $this->h_call('GET', '/api/messages?box=sent')->json('box'));
    }

    public function test_wages_and_the_sales_figure_are_behind_f_vpsd(): void
    {
        DB::table('staff')->where('id', $this->staff('James')->id)->update(['hourly_rate' => 500]);
        $plain = $this->h_call('GET', '/api/me/personal', [], 'James')->assertOk();
        $this->assertNull($plain->json('wages'));
        $this->assertNull($plain->json('sales_figure'));

        $this->grant('James', 'F_VPSD');
        $full = $this->h_call('GET', '/api/me/personal', [], 'James')->assertOk();
        $this->assertSame('500.00', $full->json('wages.hourly_rate'));
        $this->assertNotNull($full->json('sales_figure'));
    }

    public function test_the_sales_figure_is_rounded_down_and_shown_only_to_f_vpsd_holders(): void
    {
        config(['pos.sales_figure.round_down_to' => 5]);
        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'x', 'guest_count' => 1], 'James')->json('order_id');
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->value('id'), 'revision' => Order::find($o)->revision, 'qty' => 2], 'James')->assertOk();   // 12.00

        $this->assertNull(collect($this->h_call('GET', '/api/tables/all_tables', [], 'James')->json('waiters'))->firstWhere('name', 'James')['sales_figure']);
        $this->grant('Kerry', 'F_VPSD');
        $row = collect($this->h_call('GET', '/api/tables/all_tables')->json('waiters'))->firstWhere('name', 'James');
        $this->assertSame(10, $row['sales_figure']);   // 12.00 rounded down to a multiple of 5
    }

    // ------------------------------------------------------------ barcodes

    public function test_barcodes_are_validated_unique_and_printing_needs_the_quantity_twice(): void
    {
        $a = Item::where('sku', 'lemon-cake')->value('id');
        $b = Item::where('sku', '!=', 'lemon-cake')->value('id');
        $this->h_call('PUT', "/api/barcodes/items/$a", ['barcode' => '4006381333932'])->assertStatus(422)->assertJsonPath('code', 'BAD_CHECKSUM');
        $this->h_call('PUT', "/api/barcodes/items/$a", ['barcode' => '4006381333931'])->assertOk();
        $this->h_call('PUT', "/api/barcodes/items/$b", ['barcode' => '4006381333931'])->assertStatus(409)->assertJsonPath('code', 'BARCODE_TAKEN');
        $this->h_call('PUT', "/api/barcodes/items/$b", ['barcode' => 'bad*code'])->assertStatus(422);

        $this->h_call('GET', '/api/catalog/barcode/4006381333931')->assertOk()->assertJsonPath('item.id', $a);
        $this->h_call('GET', '/api/catalog/barcode/0000000')->assertStatus(404);

        $this->h_call('POST', '/api/barcodes/print', ['item_id' => $a, 'qty' => 24, 'confirm_qty' => 42])->assertStatus(422)->assertJsonPath('code', 'QTY_NOT_CONFIRMED');
        $this->h_call('POST', '/api/barcodes/print', ['item_id' => $b, 'qty' => 2, 'confirm_qty' => 2])->assertStatus(422)->assertJsonPath('code', 'NO_BARCODE');
        $job = $this->h_call('POST', '/api/barcodes/print', ['item_id' => $a, 'qty' => 24, 'confirm_qty' => 24])->assertStatus(201)->json('job.id');
        $this->assertSame('pending', $this->h_call('GET', '/api/barcodes')->json('jobs.0.status'));
        $this->h_call('POST', "/api/barcodes/jobs/$job/confirm", ['outcome' => 'confirmed'])->assertOk();
        $this->h_call('POST', "/api/barcodes/jobs/$job/confirm", ['outcome' => 'failed'])->assertStatus(409);
        $this->h_call('GET', '/api/barcodes', [], 'James')->assertStatus(403);
    }
}
