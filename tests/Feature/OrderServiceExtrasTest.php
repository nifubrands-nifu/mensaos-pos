<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/** Closed orders by external number and who may see the customer, restoring a booking, starting a banquet, guest consent. */
class OrderServiceExtrasTest extends PosApiTestCase
{
    private function h_call(string $m, string $u, array $b = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($m, $u, $b);
    }

    private function closedOrder(): Order
    {
        $o = Order::findOrFail($this->h_call('POST', '/api/takeout/create', ['customer_name' => 'Ann', 'customer_phone' => '0700000000', 'guest_count' => 1])->json('order_id'));
        $o->forceFill(['status' => 'closed', 'closed_at' => now(), 'external_number' => 'GLO-9917', 'closed_by_staff_id' => $this->staff('Kerry')->id])->save();

        return $o;
    }

    public function test_a_closed_order_is_found_by_the_number_a_third_party_gave_it(): void
    {
        $o = $this->closedOrder();
        $r = $this->h_call('GET', '/api/order-lists?state=closed&q=GLO-9917')->assertOk();
        $this->assertSame([$o->id], collect($r->json('orders'))->pluck('id')->all());
        $this->assertSame([], $this->h_call('GET', '/api/order-lists?state=closed&q=NOPE-1')->json('orders'));
    }

    public function test_customer_details_of_a_closed_order_need_their_right(): void
    {
        $o = $this->closedOrder();
        $c = Customer::create(['name' => 'Joy', 'phone' => '0711', 'is_active' => true]);
        DB::table('order_customers')->insert(['order_id' => $o->id, 'customer_id' => $c->id]);
        $this->h_call('GET', "/api/order-lists/{$o->id}")->assertOk()->assertJsonPath('order.customer.guest.name', 'Joy');
        DB::table('staff_permissions')->where('staff_id', $this->staff('Kerry')->id)->where('permission_code', 'CLOSED_ORDER_CUSTOMER_VIEW')->delete();
        $this->h_call('GET', "/api/order-lists/{$o->id}")->assertOk()->assertJsonPath('order.customer.hidden', true);
    }

    public function test_a_canceled_booking_can_be_restored_and_a_banquet_started_and_unstarted(): void
    {
        $at = now()->addDay()->setTime(19, 0)->toDateTimeString();
        $id = $this->h_call('POST', '/api/reservations', ['kind' => 'banquet', 'starts_at' => $at, 'guests' => 20, 'customer_name' => 'Araya', 'phone' => '0700', 'table_ids' => []])->assertStatus(201)->json('reservation.id');
        $this->h_call('POST', "/api/reservations/$id/restore")->assertStatus(409);   // still active
        $this->h_call('POST', "/api/reservations/$id/start", ['started' => true])->assertOk()->assertJsonPath('reservation.started', true);
        $this->h_call('POST', "/api/reservations/$id/start", ['started' => false])->assertOk()->assertJsonPath('reservation.started', false);
        $this->h_call('POST', "/api/reservations/$id/cancel", ['reason' => 'Canceled by guest'])->assertOk();
        $this->h_call('POST', "/api/reservations/$id/restore")->assertOk();
        $this->assertSame('booked', DB::table('reservations')->where('id', $id)->value('status'));
    }

    public function test_declining_data_processing_clears_contact_details(): void
    {
        $id = $this->h_call('POST', '/api/guests', ['name' => 'Zed', 'phone' => '0722', 'email' => 'z@example.com', 'data_consent' => true])->assertStatus(201)->json('guest.id');
        $this->assertSame('z@example.com', Customer::find($id)->email);
        $this->h_call('PUT', "/api/guests/$id", ['name' => 'Zed', 'data_consent' => false])->assertOk();
        $c = Customer::find($id);
        $this->assertNull($c->email);
        $this->assertFalse((bool) $c->data_consent);
    }
}
