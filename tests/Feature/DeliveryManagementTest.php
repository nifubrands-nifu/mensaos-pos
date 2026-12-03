<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Delivery\DeliveryService;
use Illuminate\Support\Facades\DB;

/** Delivery and pickup lifecycle: permissions, rules, audit trail. Rules come from the delivery guide; permissions are defined in the Back Office. */
class DeliveryManagementTest extends PosApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // the delivery desk runs on James's till: give him the whole delivery set (individual tests revoke one to prove it is checked)
        $codes = array_values(array_filter(array_keys(config('pos.permissions')), fn ($c) => str_starts_with($c, 'DELIVERY_') || str_starts_with($c, 'PAYMENT_')));
        $this->staff('James')->permissions()->syncWithoutDetaching($codes);
    }

    private function h_call(string $method, string $url, array $body = [], string $as = 'James')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    private function revoke(string $who, string $code): void
    {
        DB::table('staff_permissions')->where('staff_id', $this->staff($who)->id)->where('permission_code', $code)->delete();
    }

    private function make(array $over = [], string $as = 'James'): int
    {
        return $this->h_call('POST', '/api/delivery', $over + ['customer_name' => 'Joy', 'customer_phone' => '0711222333', 'address' => ['street' => 'Kilimani Rd 5', 'district' => 'Kilimani']], $as)->assertStatus(201)->json('order_id');
    }

    /** An order with one item sent to the kitchen and finished. */
    private function ready(int $o): void
    {
        $item = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => $item, 'revision' => Order::find($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::find($o)->revision])->assertOk();
        OrderItem::where('order_id', $o)->update(['status' => 'ready']);
    }

    private function cmd(int $o, string $c, array $b = [], string $as = 'James')
    {
        return $this->h_call('POST', "/api/delivery/$o/$c", $b, $as);
    }

    public function test_phone_numbers_are_normalised_and_the_customer_is_remembered(): void
    {
        $this->assertSame(DeliveryService::normalisePhone('0711 222 333'), DeliveryService::normalisePhone('0711-222-333'));
        $this->make();
        $this->make();
        $this->assertSame(1, Customer::where('phone_normalised', DeliveryService::normalisePhone('0711222333'))->count());
    }

    public function test_a_delivery_needs_an_address_and_a_phone(): void
    {
        $this->h_call('POST', '/api/delivery', ['customer_name' => 'Joy', 'customer_phone' => '0711222333'])->assertStatus(422)->assertJsonPath('code', 'ADDRESS_REQUIRED');
        $this->h_call('POST', '/api/delivery', ['customer_name' => 'Joy', 'address' => 'Rd 5'])->assertStatus(422)->assertJsonPath('code', 'CUSTOMER_REQUIRED');
    }

    public function test_high_risk_customers_need_an_acknowledgement(): void
    {
        $this->make();
        $c = Customer::firstWhere('phone_normalised', DeliveryService::normalisePhone('0711222333'));
        $this->h_call('POST', "/api/delivery/customers/{$c->id}/risk", ['high_risk' => true, 'note' => 'Refused two orders'], 'Kerry')->assertOk();
        $this->h_call('POST', '/api/delivery', ['customer_id' => $c->id, 'address' => 'Rd 5'])->assertStatus(409)->assertJsonPath('code', 'HIGH_RISK');
        $this->h_call('POST', '/api/delivery', ['customer_id' => $c->id, 'address' => 'Rd 5', 'risk_ack' => true])->assertStatus(201);
    }

    public function test_marking_high_risk_needs_its_permission(): void
    {
        $this->make();
        $this->revoke('James', 'DELIVERY_HIGH_RISK_MANAGE');
        $c = Customer::firstOrFail();
        $this->h_call('POST', "/api/delivery/customers/{$c->id}/risk", ['high_risk' => true, 'note' => 'x'], 'James')->assertStatus(403);
    }

    public function test_creating_needs_the_create_permission(): void
    {
        $this->revoke('James', 'DELIVERY_ORDER_CREATE');
        $this->revoke('James', 'DELIVERY_ORDER_MANAGE');   // either one lets a person create
        $this->h_call('POST', '/api/delivery', ['customer_name' => 'Joy', 'customer_phone' => '0711222333', 'address' => 'Rd 5'])->assertStatus(403);
    }

    public function test_a_future_order_waits_as_scheduled_until_preparation_starts(): void
    {
        $o = $this->make(['promise_minutes' => 240]);
        $this->assertSame('scheduled', DeliveryService::state(Order::find($o)));
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::find($o)->revision])->assertOk();
        $this->cmd($o, 'prepare')->assertOk();
        $this->assertNotSame('scheduled', DeliveryService::state(Order::find($o)));
    }

    public function test_dispatch_checks_then_delivered_return_and_close(): void
    {
        $o = $this->make();
        $driver = $this->staff('Eugene')->id;
        $this->cmd($o, 'dispatch', ['driver_id' => $driver])->assertStatus(409)->assertJsonPath('code', 'UNSENT_ITEMS');
        $this->ready($o);
        $this->cmd($o, 'dispatch')->assertStatus(422)->assertJsonPath('code', 'COURIER_REQUIRED');
        $this->cmd($o, 'dispatch', ['driver_id' => $driver])->assertOk()->assertJsonPath('state', 'out');
        $this->cmd($o, 'close')->assertStatus(409)->assertJsonPath('code', 'BAD_STATE');
        $this->cmd($o, 'delivered')->assertOk()->assertJsonPath('state', 'delivered');
        $this->cmd($o, 'close')->assertStatus(409);   // unpaid and the driver has not returned
        $this->cmd($o, 'return', ['cash' => 0])->assertOk();
        $this->assertContains(Order::find($o)->delivery_state, ['delivered']);
        $types = DB::table('delivery_events')->where('order_id', $o)->pluck('type')->all();
        $this->assertContains('order_created', $types);
        $this->assertContains('dispatched', $types);
    }

    public function test_payment_at_dispatch_blocks_a_driver_leaving_unpaid(): void
    {
        $o = $this->make();
        $this->ready($o);
        $o2 = Order::find($o);
        $o2->update(['delivery_policy' => ['payment_policy' => 'at_dispatch', 'packing_enabled' => false] + (array) $o2->delivery_policy]);
        $this->cmd($o, 'dispatch', ['driver_id' => $this->staff('Eugene')->id])->assertStatus(409);
    }

    public function test_closing_needs_its_permission_and_cancelling_needs_a_reason(): void
    {
        $o = $this->make();
        $this->revoke('James', 'DELIVERY_CLOSE');
        $this->cmd($o, 'close')->assertStatus(403);
        $this->cmd($o, 'cancel', ['reason_code' => ''])->assertStatus(422);
        $this->cmd($o, 'cancel', ['reason_code' => 'customer'])->assertOk()->assertJsonPath('state', 'cancelled');
        $this->cmd($o, 'problem', ['comment' => 'late call'])->assertStatus(409)->assertJsonPath('code', 'ORDER_TERMINAL');
    }

    public function test_problem_flag_can_be_set_and_cleared(): void
    {
        $o = $this->make();
        $this->cmd($o, 'problem', ['comment' => 'Customer not answering'])->assertOk();
        $this->assertSame('Customer not answering', Order::find($o)->problem_comment);
        $this->cmd($o, 'problem', ['clear' => true])->assertOk();
        $this->assertNull(Order::find($o)->problem_comment);
    }

    public function test_a_stale_version_is_refused(): void
    {
        $o = $this->make();
        $v = (int) Order::find($o)->delivery_version;
        $this->cmd($o, 'problem', ['comment' => 'first', 'expected_version' => $v])->assertOk();
        $this->cmd($o, 'problem', ['comment' => 'second', 'expected_version' => $v])->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT');
    }

    public function test_an_order_that_is_out_blocks_closing_the_till(): void
    {
        $o = $this->make();
        $this->ready($o);
        $this->cmd($o, 'dispatch', ['driver_id' => $this->staff('Eugene')->id])->assertOk();
        $this->assertNotEmpty(app(DeliveryService::class)->blockingTillClose());
    }

    public function test_the_board_lists_orders_with_counts_and_the_detail_has_a_timeline(): void
    {
        $o = $this->make();
        $this->h_call('GET', '/api/delivery')->assertOk()->assertJsonStructure(['orders', 'counts']);
        $this->h_call('GET', "/api/delivery/$o")->assertOk()->assertJsonStructure(['timeline']);
    }

    public function test_unknown_commands_are_not_routed(): void
    {
        $o = $this->make();
        $this->cmd($o, 'explode')->assertStatus(404);
    }
}
