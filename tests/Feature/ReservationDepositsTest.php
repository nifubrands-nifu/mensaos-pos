<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Company;
use App\Models\CreditAccount;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\RestaurantTable;

/** Deposits on bookings, banquet menus, and company credit accounts. */
class ReservationDepositsTest extends PosApiTestCase
{
    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    private function book(array $over = []): int
    {
        return $this->h_call('POST', '/api/reservations', $over + ['kind' => 'reservation', 'starts_at' => now()->addMinutes(5)->toDateTimeString(), 'guests' => 4, 'customer_name' => 'Araya'])->assertStatus(201)->json('reservation.id');
    }

    private function cake(): int
    {
        return Item::where('sku', 'lemon-cake')->firstOrFail()->id;   // 6.00
    }

    /** Seats the booking and puts qty lemon cakes on its order, sent to the kitchen. */
    private function seatedOrder(int $res, int $qty = 1, string $as = 'Kerry'): int
    {
        $o = $this->h_call('POST', "/api/reservations/$res/seat", [], $as)->assertOk()->json('order_id');
        for ($i = 0; $i < $qty; $i++) {
            $this->h_call('POST', "/api/orders/$o/items", ['item_id' => $this->cake(), 'revision' => Order::findOrFail($o)->revision], $as)->assertOk();
        }
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision], $as)->assertOk();

        return $o;
    }

    public function test_deposit_is_recorded_and_shown_and_non_cash_needs_a_reference(): void
    {
        $id = $this->book();
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 20, 'method' => 'card'])->assertStatus(422)->assertJsonPath('code', 'REFERENCE_REQUIRED');
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 20, 'method' => 'card', 'reference' => 'SLIP-991'])->assertStatus(201)
            ->assertJsonPath('reservation.deposit.balance', '20.00')->assertJsonPath('reservation.prepaid', '20.00');
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 5, 'method' => 'cash'])->assertStatus(201)->assertJsonPath('reservation.deposit.received', '25.00');
    }

    public function test_deposit_is_spent_on_the_bill_and_the_leftover_is_refunded_with_rights(): void
    {
        $id = $this->book();
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 10, 'method' => 'cash'])->assertStatus(201);
        $o = $this->seatedOrder($id);   // bill 6.00

        $this->h_call('POST', "/api/reservations/$id/deposits/refund", ['amount' => 1, 'method' => 'cash', 'reason' => 'early'])->assertStatus(409)->assertJsonPath('code', 'DEPOSIT_IN_USE');
        $this->h_call('GET', "/api/orders/$o/settle-options")->assertOk()->assertJsonPath('deposit.available', '10.00');
        $r = $this->h_call('POST', "/api/orders/$o/payments/deposit")->assertStatus(201)->assertJsonPath('closed', true)->assertJsonPath('applied', '6.00');
        $this->assertSame('closed', Order::findOrFail($o)->status);
        $this->assertSame('completed', Reservation::findOrFail($id)->status);
        $this->h_call('GET', "/api/reservations/$id")->assertJsonPath('reservation.deposit.balance', '4.00')->assertJsonPath('reservation.deposit.applied', '6.00');

        // refunding what is left needs REFUND: a waiter has to bring a manager's PIN
        $body = ['amount' => 4, 'method' => 'cash', 'reason' => 'bill was smaller'];
        $this->h_call('POST', "/api/reservations/$id/deposits/refund", $body, 'James')->assertStatus(403);
        $this->h_call('POST', "/api/reservations/$id/deposits/refund", array_merge($body, ['amount' => 9]), 'Kerry')->assertStatus(422)->assertJsonPath('code', 'AMOUNT_EXCEEDS_REFUNDABLE');
        $this->h_call('POST', "/api/reservations/$id/deposits/refund", $body, 'Kerry')->assertStatus(201)->assertJsonPath('reservation.deposit.balance', '0.00');
    }

    public function test_a_small_deposit_is_applied_and_the_guest_tops_up_the_rest(): void
    {
        $id = $this->book();
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 2, 'method' => 'cash'])->assertStatus(201);
        $o = $this->seatedOrder($id);   // 6.00
        $this->h_call('POST', "/api/orders/$o/payments/deposit")->assertStatus(201)->assertJsonPath('closed', false)->assertJsonPath('summary.balance', '4.00');
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => ['tendered' => 4]])->assertStatus(201);
        $this->assertSame('closed', Order::findOrFail($o)->status);
        $this->h_call('POST', "/api/orders/$o/payments/deposit")->assertStatus(409);   // nothing left to apply
    }

    public function test_deposit_payments_cannot_be_refunded_as_sales(): void
    {
        $id = $this->book();
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 6, 'method' => 'cash'])->assertStatus(201);
        $o = $this->seatedOrder($id);
        $p = $this->h_call('POST', "/api/orders/$o/payments/deposit")->assertStatus(201)->json('payment.id');
        $this->h_call('POST', '/api/refunds', ['payment_id' => $p, 'amount' => 1, 'reason' => 'oops', 'manual' => true])->assertStatus(422)->assertJsonPath('code', 'REFUND_NOT_SUPPORTED');
    }

    public function test_cancelled_booking_deposit_can_be_refunded_after_a_reason(): void
    {
        $id = $this->book(['starts_at' => now()->addDay()->toDateTimeString()]);
        $this->h_call('POST', "/api/reservations/$id/deposits", ['amount' => 30, 'method' => 'cash'])->assertStatus(201);
        $this->h_call('POST', "/api/reservations/$id/deposits/refund", ['amount' => 30, 'method' => 'cash', 'reason' => 'cancelled'])->assertStatus(409);
        $this->h_call('POST', "/api/reservations/$id/cancel", [])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->h_call('POST', "/api/reservations/$id/cancel", ['reason' => 'guest called'])->assertOk();
        $this->h_call('POST', "/api/reservations/$id/deposits/refund", ['amount' => 30, 'method' => 'cash', 'reason' => 'guest cancelled'], 'Kerry')->assertStatus(201);
    }

    public function test_floor_plan_marks_tables_already_booked_and_names_sections(): void
    {
        $t = RestaurantTable::with('section')->firstOrFail();
        $at = now()->addDay()->setTime(19, 0);
        $this->book(['table_ids' => [$t->id], 'starts_at' => $at->toDateTimeString(), 'customer_name' => 'Hold']);
        $f = $this->h_call('GET', '/api/reservations/floor?starts_at='.urlencode($at->copy()->addMinutes(30)->toDateTimeString()).'&duration_minutes=120')->assertOk();
        $row = collect($f->json('sections'))->flatMap(fn ($s) => $s['tables'])->firstWhere('id', $t->id);
        $this->assertStringContainsString('Hold', $row['booked']);
        $free = $this->h_call('GET', '/api/reservations/floor?starts_at='.urlencode($at->copy()->addHours(5)->toDateTimeString()))->json('sections');
        $this->assertNull(collect($free)->flatMap(fn ($s) => $s['tables'])->firstWhere('id', $t->id)['booked']);
        $this->assertStringContainsString($t->section->name, $this->h_call('GET', '/api/reservations?date='.$at->toDateString())->json('reservations.0.rooms'));
    }

    public function test_banquet_menu_lines_a_special_menu_and_seating_puts_them_on_the_order(): void
    {
        $id = $this->book(['kind' => 'banquet', 'guests' => 10]);
        $menu = $this->h_call('POST', '/api/banquet-menus', ['name' => 'Wedding set', 'lines' => [['item_id' => $this->cake(), 'qty' => 1, 'per_guest' => true]]])->assertStatus(201)->json('id');
        $this->h_call('POST', '/api/banquet-menus', ['name' => 'Wedding set', 'lines' => [['item_id' => $this->cake(), 'qty' => 1]]])->assertStatus(422);
        $this->h_call('PUT', "/api/reservations/$id/items", ['lines' => [], 'menu_id' => $menu])->assertOk()->assertJsonPath('reservation.items.0.qty', 10);
        $this->h_call('PUT', "/api/reservations/$id/items", ['lines' => [['item_id' => $this->cake(), 'qty' => 3]]])->assertOk()->assertJsonPath('reservation.items.0.qty', 3);
        $o = $this->h_call('POST', "/api/reservations/$id/seat")->assertOk()->json('order_id');
        $this->assertSame(3, (int) Order::findOrFail($o)->items()->where('item_id', $this->cake())->sum('qty'));
        $this->h_call('PUT', "/api/reservations/$id/items", ['lines' => []])->assertStatus(409);   // too late to change once seated
    }

    // ------------------------------------------------------------ credit

    private function company(): Company
    {
        return Company::create(['name' => 'Acme Events', 'is_active' => true]);
    }

    public function test_credit_account_needs_approval_before_a_bill_can_go_on_it(): void
    {
        $c = $this->company();
        $acct = $this->h_call('POST', '/api/credit/accounts', ['company_id' => $c->id, 'requested_limit' => 100], 'James')->assertStatus(201)->assertJsonPath('account.status', 'pending')->json('account.id');
        $o = $this->seatedOrder($this->book(['company_id' => $c->id]));

        $this->h_call('POST', "/api/orders/$o/payments/credit", ['company_id' => $c->id])->assertStatus(409)->assertJsonPath('code', 'CREDIT_NOT_ACTIVE');
        $this->h_call('POST', "/api/credit/accounts/$acct/approve", ['credit_limit' => 100], 'James')->assertStatus(403);
        $this->h_call('POST', "/api/credit/accounts/$acct/approve", ['credit_limit' => 100, 'authorizer_pin' => '1234'], 'James')->assertOk()->assertJsonPath('account.status', 'approved');
        $this->assertSame('approved', CreditAccount::findOrFail($acct)->status);

        $this->h_call('POST', "/api/orders/$o/payments/credit", ['company_id' => $c->id])->assertStatus(201)->assertJsonPath('closed', true)->assertJsonPath('charged', '6.00');
        $this->h_call('GET', "/api/credit/accounts/$acct")->assertJsonPath('account.balance', '6.00')->assertJsonPath('entries.0.type', 'charge');
    }

    public function test_charging_needs_the_credit_right_and_the_limit_needs_an_approver(): void
    {
        $c = $this->company();
        $acct = $this->h_call('POST', '/api/credit/accounts', ['company_id' => $c->id])->json('account.id');
        $this->h_call('POST', "/api/credit/accounts/$acct/approve", ['credit_limit' => 5])->assertOk();

        $o = $this->seatedOrder($this->book(), 1, 'James');   // bill 6.00, limit 5.00
        $this->h_call('POST', "/api/orders/$o/payments/credit", ['company_id' => $c->id], 'James')->assertStatus(403);
        $this->h_call('POST', "/api/orders/$o/payments/credit", ['company_id' => $c->id, 'amount' => 6, 'authorizer_pin' => '1234'], 'James')->assertStatus(201);   // PIN holder is a manager: may exceed
        $this->assertSame('6.00', number_format(\App\Services\Service\CreditService::balanceCents($acct) / 100, 2, '.', ''));
    }

    public function test_company_payments_reduce_the_balance_and_cannot_exceed_it(): void
    {
        $c = $this->company();
        $acct = $this->h_call('POST', '/api/credit/accounts', ['company_id' => $c->id])->json('account.id');
        $this->h_call('POST', "/api/credit/accounts/$acct/approve", ['credit_limit' => 500])->assertOk();
        $o = $this->seatedOrder($this->book());
        $p = $this->h_call('POST', "/api/orders/$o/payments/credit", ['company_id' => $c->id])->assertStatus(201)->json('payment.id');

        $this->h_call('POST', "/api/credit/accounts/$acct/payments", ['amount' => 10, 'method' => 'cash'])->assertStatus(422)->assertJsonPath('code', 'AMOUNT_EXCEEDS_BALANCE');
        $this->h_call('POST', "/api/credit/accounts/$acct/payments", ['amount' => 2, 'method' => 'bank'])->assertStatus(422)->assertJsonPath('code', 'REFERENCE_REQUIRED');
        $this->h_call('POST', "/api/credit/accounts/$acct/payments", ['amount' => 2, 'method' => 'bank', 'reference' => 'TRF-1'])->assertStatus(201)->assertJsonPath('account.balance', '4.00');
        $this->h_call('POST', '/api/refunds', ['payment_id' => $p, 'amount' => 1, 'reason' => 'oops', 'manual' => true])->assertStatus(422)->assertJsonPath('code', 'REFUND_NOT_SUPPORTED');
    }

    public function test_a_suspended_account_cannot_be_charged(): void
    {
        $c = $this->company();
        $acct = $this->h_call('POST', '/api/credit/accounts', ['company_id' => $c->id])->json('account.id');
        $this->h_call('POST', "/api/credit/accounts/$acct/approve", ['credit_limit' => 500])->assertOk();
        $this->h_call('POST', "/api/credit/accounts/$acct/suspend", ['reason' => 'late payer'])->assertOk()->assertJsonPath('account.status', 'suspended');
        $o = $this->seatedOrder($this->book());
        $this->h_call('POST', "/api/orders/$o/payments/credit", ['company_id' => $c->id])->assertStatus(409)->assertJsonPath('code', 'CREDIT_NOT_ACTIVE');
    }

    public function test_the_booking_window_uses_the_floor_plan_picker_and_the_credit_page_exists(): void
    {
        $html = file_get_contents(resource_path('pages/banquets-reservations.html'));
        foreach (['brmPickTables', 'brmTableChips', 'brmDepAmount', 'brmMenuBtn', 'brmCompany', 'core/table-picker.js', 'core/product-search.js'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('id="brmRoom"', $html);
        $this->assertStringNotContainsString('hold Ctrl', $html);
        $js = file_get_contents(public_path('assets/js/banquets-reservations.js'));
        $this->assertStringContainsString('TablePicker.open', $js);
        $this->assertStringContainsString('api/reservations/${r.id}/deposits/refund', $js);
        $this->get('/credit-accounts')->assertOk()->assertSee('credit-accounts.js', false);
        $this->assertStringContainsString("'__deposit'", file_get_contents(public_path('assets/js/order-screen.js')));
    }
}
