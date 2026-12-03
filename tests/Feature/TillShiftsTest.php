<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\HouseAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TillShift;

/** Phase 10m: shifts are opened on purpose, payments wait for one, and closing deals with every open order. */
class TillShiftsTest extends PosApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->staff('James')->permissions()->syncWithoutDetaching(['CASH_CLOSE_TILL']);   // a server may count and close their own till
    }

    protected bool $openTills = false;

    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    private function openShift(string $as, float $amount = 0, string $comment = ''): void
    {
        $this->h_call('POST', '/api/till/open', ['opening_amount' => $amount, 'comment' => $comment], $as)->assertStatus(201);
    }

    /** A tab with one lemon cake (6.00) sent to the kitchen. No shift needed for any of this. */
    private function firedTab(string $as = 'James'): int
    {
        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'T-'.uniqid(), 'guest_count' => 1], $as)->assertOk()->json('order_id');
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision], $as)->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision], $as)->assertOk();

        return $o;
    }

    public function test_orders_and_firing_work_without_a_shift_but_payment_does_not(): void
    {
        $o = $this->firedTab('James');
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'cash'], 'James')->assertStatus(409)->assertJsonPath('code', 'NO_OPEN_SHIFT');
        $this->assertSame(0, Payment::count());
        $this->openShift('James');
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'cash'], 'James')->assertStatus(201);
    }

    public function test_opening_needs_a_comment_when_there_is_an_opening_amount(): void
    {
        $this->h_call('POST', '/api/till/open', ['opening_amount' => 50], 'James')->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $r = $this->h_call('POST', '/api/till/open', ['opening_amount' => 50, 'comment' => 'Float'], 'James')->assertStatus(201);
        $this->assertSame('50.00', $r->json('shift.opening_float'));
        $this->assertSame('Float', $r->json('shift.open_note'));
        $this->assertDatabaseHas('audit_log', ['event_type' => 'till_opened']);
        $this->h_call('POST', '/api/till/open', ['opening_amount' => 0], 'James')->assertStatus(409)->assertJsonPath('code', 'SHIFT_ALREADY_OPEN');
    }

    public function test_cash_cannot_move_before_a_shift_is_open(): void
    {
        $this->h_call('POST', '/api/till/deposit', ['amount' => 10])->assertStatus(409)->assertJsonPath('code', 'NO_OPEN_SHIFT');
    }

    public function test_closing_lists_open_orders_with_their_servers(): void
    {
        $this->openShift('James');
        $this->openShift('Kerry');
        $o = $this->firedTab('James');
        $mine = $this->h_call('GET', '/api/till/close-check', [], 'James')->assertOk()->json('pending');
        $this->assertCount(1, $mine);
        $this->assertSame($o, $mine[0]['order_id']);
        $this->assertSame('James', $mine[0]['waiter']);
        $this->assertSame('6.00', $mine[0]['balance']);
        // The manager sees the whole venue's.
        $this->assertSame([$o], array_column($this->h_call('GET', '/api/till/close-check', [], 'Kerry')->json('pending'), 'order_id'));
        $this->h_call('POST', '/api/till/close', ['counted_cash' => 0], 'James')->assertStatus(409)->assertJsonPath('code', 'OPEN_ORDERS')->assertJsonPath('pending.0.order_id', $o);
        $this->assertSame('open', TillShift::where('cashier_id', $this->staff('James')->id)->first()->status);
    }

    public function test_an_empty_order_does_not_block_closing(): void
    {
        $this->openShift('James');
        $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'empty', 'guest_count' => 1], 'James')->assertOk();
        $this->h_call('POST', '/api/till/close', ['counted_cash' => 0], 'James')->assertOk();
    }

    public function test_carrying_orders_over_needs_the_right_or_a_pin_and_lets_the_till_close(): void
    {
        $this->openShift('James');
        $o = $this->firedTab('James');
        $body = ['orders' => [['order_id' => $o, 'action' => 'carry']]];
        $this->h_call('POST', '/api/till/resolve-orders', $body, 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $r = $this->h_call('POST', '/api/till/resolve-orders', $body + ['authorizer_pin' => '1234'], 'James')->assertOk();
        $this->assertTrue($r->json('results.0.ok'));
        $this->assertSame([], $r->json('pending'));
        $this->assertNotNull(Order::findOrFail($o)->carried_from_shift_id);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'order_carried_to_next_shift', 'order_id' => $o]);
        $this->h_call('POST', '/api/till/close', ['counted_cash' => 0], 'James')->assertOk();
        $this->assertSame('open', Order::findOrFail($o)->status);   // still open for the next shift
        // The next shift sees it as carried, and it blocks that shift's close again.
        $this->openShift('James');
        $this->assertCount(1, $this->h_call('GET', '/api/till', [], 'James')->json('carried'));
        $this->assertCount(1, $this->h_call('GET', '/api/till/close-check', [], 'James')->json('pending'));
    }

    public function test_staff_to_pay_settles_the_order_to_the_servers_account(): void
    {
        $this->h_call('POST', '/api/house-accounts/staff')->assertStatus(201);
        $this->openShift('James');
        $o = $this->firedTab('James');
        $body = ['orders' => [['order_id' => $o, 'action' => 'staff']]];
        $this->h_call('POST', '/api/till/resolve-orders', $body, 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $r = $this->h_call('POST', '/api/till/resolve-orders', $body + ['authorizer_pin' => '1234'], 'James')->assertOk();
        $this->assertTrue($r->json('results.0.ok'));
        $this->assertSame('closed', Order::findOrFail($o)->status);
        $acct = HouseAccount::where('staff_id', $this->staff('James')->id)->firstOrFail();
        $this->assertDatabaseHas('house_account_entries', ['account_id' => $acct->id, 'type' => 'charge', 'order_id' => $o, 'amount' => 6.00]);
        $this->assertDatabaseHas('payments', ['order_id' => $o, 'method' => 'house', 'status' => 'succeeded']);
        $this->h_call('POST', '/api/till/close', ['counted_cash' => 0], 'James')->assertOk();
        // It is a settlement, not a sale of cash: nothing to refund.
        $pid = Payment::where('order_id', $o)->value('id');
        $this->h_call('POST', '/api/refunds', ['payment_id' => $pid, 'amount' => 1, 'reason' => 'no way'], 'Kerry')->assertStatus(422)->assertJsonPath('code', 'REFUND_NOT_SUPPORTED');
    }

    public function test_a_server_without_a_staff_account_is_reported_per_order(): void
    {
        $this->openShift('James');
        $o = $this->firedTab('James');
        $r = $this->h_call('POST', '/api/till/resolve-orders', ['orders' => [['order_id' => $o, 'action' => 'staff']], 'authorizer_pin' => '1234'], 'James')->assertOk();
        $this->assertFalse($r->json('results.0.ok'));
        $this->assertSame('NO_STAFF_ACCOUNT', $r->json('results.0.code'));
        $this->assertCount(1, $r->json('pending'));
        $this->assertSame('open', Order::findOrFail($o)->status);
    }

    public function test_the_pay_screen_can_settle_to_a_house_account_and_offers_the_servers_own(): void
    {
        $this->h_call('POST', '/api/house-accounts/staff');
        $this->openShift('James');
        $o = $this->firedTab('James');
        $mine = HouseAccount::where('staff_id', $this->staff('James')->id)->firstOrFail();
        $opts = $this->h_call('GET', "/api/orders/$o/settle-options", [], 'James')->assertOk();
        $this->assertSame($mine->id, $opts->json('default_house_id'));
        $this->h_call('POST', "/api/orders/$o/payments/house", ['account_id' => $mine->id], 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->h_call('POST', "/api/orders/$o/payments/house", ['account_id' => $mine->id, 'authorizer_pin' => '1234'], 'James')->assertStatus(201)->assertJsonPath('closed', true);
    }

    public function test_handing_over_is_blocked_while_orders_are_open(): void
    {
        $this->openShift('Kerry');
        $this->firedTab('Kerry');
        $this->h_call('POST', '/api/till/handover', ['to_staff_id' => $this->staff('James')->id, 'counted_cash' => 0], 'Kerry')->assertStatus(409)->assertJsonPath('code', 'OPEN_ORDERS');
    }
}
