<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\GuestBill;
use App\Models\Order;
use App\Models\RestaurantTable;

/** One tap splits a whole table's bill N ways, with a bill for each share that adds up to the cent. */
class SplitBillEvenlyTest extends PosApiTestCase
{
    private function table(string $as, array $skus = ['lemon-cake', 'lemon-cake', 'lemon-cake'], int $nth = 0): int
    {
        $t = RestaurantTable::orderBy('id')->skip($nth)->first();
        $id = $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('o', true)])->postJson('/api/orders/open', ['table_id' => $t->id, 'guest_count' => 1])->assertOk()->json('order_id');
        foreach ($skus as $sku) {
            $this->signIn($as)->postJson("/api/orders/$id/items", ['item_id' => Item::where('sku', $sku)->firstOrFail()->id, 'revision' => Order::findOrFail($id)->revision])->assertOk();
        }

        return $id;
    }

    private function split(int $id, int $n, string $as = 'Kerry', array $extra = [])
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('s', true)])->postJson("/api/orders/$id/guest-bill/split", ['revision' => Order::findOrFail($id)->revision, 'parts' => $n] + $extra);
    }

    public function test_a_manager_splits_the_table_three_ways_and_the_bills_add_up_exactly(): void
    {
        $id = $this->table('Kerry');
        $whole = (float) $this->signIn('Kerry')->getJson("/api/orders/$id/totals")->assertOk()->json('totals.total');
        $r = $this->split($id, 3)->assertOk();
        $this->assertCount(3, $r->json('bills'));
        $this->assertSame([[1], [2], [3]], array_column($r->json('bills'), 'guests'));
        $this->assertSame(3, GuestBill::where('order_id', $id)->where('status', 'active')->count());
        $this->assertEqualsWithDelta($whole, array_sum(array_column($r->json('bills'), 'total')), 0.001);
        $this->assertSame('guest_bill_printed', Order::findOrFail($id)->status);
    }

    public function test_a_server_without_the_split_right_is_refused_until_a_manager_confirms_with_a_pin(): void
    {
        $id = $this->table('James');
        $this->split($id, 2, 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->assertSame(0, GuestBill::where('order_id', $id)->count());
        $this->split($id, 2, 'James', ['authorizer_pin' => '1234'])->assertOk();
        $this->assertSame(2, GuestBill::where('order_id', $id)->where('status', 'active')->count());
    }

    public function test_bad_counts_a_second_split_and_an_empty_table_are_refused(): void
    {
        $id = $this->table('Kerry');
        $this->split($id, 1)->assertStatus(422);
        $this->split($id, 21)->assertStatus(422);
        $this->split($id, 2)->assertOk();
        $this->split($id, 2)->assertStatus(409)->assertJsonPath('code', 'GUEST_ALREADY_BILLED');
        $empty = $this->table('Kerry', [], 1);
        $this->assertNotSame(200, $this->split($empty, 2)->status());
    }

    public function test_each_share_is_paid_against_its_own_bill(): void
    {
        $id = $this->table('Kerry');
        $bills = $this->split($id, 3)->assertOk()->json('bills');
        $pay = fn (int $bill, array $extra = []) => $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('p', true)])
            ->postJson("/api/orders/$id/payments", ['plugin_id' => 'cash', 'fields' => [], 'guest_bill_id' => $bill] + $extra);
        $r = $pay($bills[0]['id'])->assertStatus(201);
        $this->assertEqualsWithDelta((float) $bills[0]['total'], (float) $r->json('payment.amount'), 0.001);
        $this->assertSame('0.00', collect($r->json('order.guest_bills'))->firstWhere('id', $bills[0]['id'])['balance']);
        $this->assertNotSame('0.00', collect($r->json('order.guest_bills'))->firstWhere('id', $bills[1]['id'])['balance']);
        $this->assertSame('active', Order::findOrFail($id)->status === 'closed' ? 'closed' : 'active');   // the table stays open until all shares are paid
        $pay($bills[0]['id'])->assertStatus(409)->assertJsonPath('code', 'BILL_ALREADY_PAID');
        $pay($bills[1]['id'], ['amount' => 9999])->assertStatus(422)->assertJsonPath('code', 'AMOUNT_EXCEEDS_BILL');
        $pay($bills[1]['id'])->assertStatus(201);
        $pay($bills[2]['id'])->assertStatus(201);
        $this->assertSame('closed', Order::findOrFail($id)->status);
    }
}
