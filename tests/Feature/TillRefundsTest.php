<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plugin;
use App\Models\Refund;
use App\Models\TillShift;

/** Phase 8b: till shifts, cash movements, refunds and the payments report. */
class TillRefundsTest extends PosApiTestCase
{
    private function paidOrder(string $as = 'Kerry', array $fields = []): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();
        $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => $fields])->assertStatus(201);

        return $o;
    }

    private function till(string $path, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('t', true)])->postJson("/api/till/$path", $body);
    }

    public function test_a_cash_payment_is_stamped_with_the_open_shift_and_counts_towards_expected_cash(): void
    {
        $this->paidOrder();
        $s = $this->signIn('Kerry')->getJson('/api/till')->assertOk()->json('shift');
        $this->assertSame('open', $s['status']);
        $this->assertSame('6.00', $s['cash_sales']);
        $this->assertSame('6.00', $s['expected_cash']);
        $this->assertSame(1, Payment::whereNotNull('shift_id')->count());
    }

    public function test_deposit_withdraw_and_no_sale_update_the_till_and_are_audited(): void
    {
        $this->till('deposit', ['amount' => 50])->assertOk()->assertJsonPath('shift.expected_cash', '50.00');
        $this->till('withdrawal', ['amount' => 20, 'reason' => 'change run'])->assertOk()->assertJsonPath('shift.expected_cash', '30.00');
        $this->till('withdrawal', ['amount' => 99, 'reason' => 'too much'])->assertStatus(422)->assertJsonPath('code', 'WITHDRAW_EXCEEDS_CASH');
        $this->till('withdrawal', ['amount' => 5])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->till('no_sale', ['reason' => 'change for a guest'])->assertOk()->assertJsonPath('shift.no_sales', 1);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'cash_withdrawal']);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'cash_no_sale']);
    }

    public function test_a_server_needs_a_managers_pin_to_move_cash(): void
    {
        $this->till('deposit', ['amount' => 10], 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->till('deposit', ['amount' => 10, 'authorizer_pin' => '1234'], 'James')->assertOk();
        $this->assertDatabaseHas('cash_movements', ['type' => 'deposit', 'authorized_by_id' => $this->staff('Kerry')->id]);
    }

    public function test_closing_records_the_variance_after_the_final_entry(): void
    {
        $this->paidOrder();
        $r = $this->finalClose('Kerry', 5, 'gave a tip back')->assertOk();
        $this->assertSame('-1.00', $r->json('shift.variance'));
        $this->assertSame('closed', $r->json('shift.status'));
        $this->assertNull($this->signIn('Kerry')->getJson('/api/till')->json('shift'));
        $this->till('close', ['counted_cash' => 5, 'note' => 'again'])->assertStatus(409)->assertJsonPath('code', 'NO_OPEN_SHIFT');
    }

    public function test_handover_closes_one_shift_and_opens_the_next_with_the_count_as_float(): void
    {
        $this->paidOrder('Kerry');
        TillShift::where('cashier_id', $this->staff('James')->id)->update(['status' => 'closed', 'closed_at' => now()]);   // the incoming cashier must have closed theirs
        $this->till('handover', ['to_staff_id' => $this->staff('James')->id, 'counted_cash' => 6])->assertOk();
        $new = TillShift::where('cashier_id', $this->staff('James')->id)->where('status', 'open')->firstOrFail();
        $this->assertSame('6.00', number_format((float) $new->opening_float, 2, '.', ''));
        $this->assertSame('closed', TillShift::where('cashier_id', $this->staff('Kerry')->id)->first()->status);
        $this->assertStringContainsString('Kerry', (string) $new->open_note);
    }

    // ------------------------------------------------------------ refunds

    private function refund(array $body, string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('r', true)])->postJson('/api/refunds', $body);
    }

    public function test_a_cash_refund_comes_out_of_the_till_and_cannot_exceed_the_payment(): void
    {
        $o = $this->paidOrder();
        $p = Payment::where('order_id', $o)->firstOrFail();
        $this->refund(['payment_id' => $p->id, 'amount' => 2.5, 'reason' => 'cold cake'])->assertStatus(201)->assertJsonPath('payment.refundable', '3.50');
        $this->assertSame('3.50', $this->signIn('Kerry')->getJson('/api/till')->json('shift.expected_cash'));
        $this->refund(['payment_id' => $p->id, 'amount' => 4, 'reason' => 'too much'])->assertStatus(422)->assertJsonPath('code', 'AMOUNT_EXCEEDS_REFUNDABLE');
        $this->refund(['payment_id' => $p->id, 'amount' => 3.5, 'reason' => 'rest of it'])->assertStatus(201);
        $this->assertSame(2, Refund::where('payment_id', $p->id)->count());
        $this->assertDatabaseHas('audit_log', ['event_type' => 'refund_issued']);
    }

    public function test_refund_needs_a_reason_the_permission_and_a_closed_order(): void
    {
        $o = $this->paidOrder('James');
        $p = Payment::where('order_id', $o)->firstOrFail();
        $this->refund(['payment_id' => $p->id, 'amount' => 1, 'reason' => 'x'], 'Kerry')->assertStatus(422);
        $this->refund(['payment_id' => $p->id, 'amount' => 1, 'reason' => 'guest unhappy'], 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->refund(['payment_id' => $p->id, 'amount' => 1, 'reason' => 'guest unhappy', 'authorizer_pin' => '1234'], 'James')->assertStatus(201);

        Order::where('id', $o)->update(['status' => 'open', 'closed_at' => null]);
        $this->refund(['payment_id' => $p->id, 'amount' => 1, 'reason' => 'while open'])->assertStatus(409)->assertJsonPath('code', 'ORDER_STILL_OPEN');
    }

    public function test_a_method_that_cannot_refund_itself_is_only_recorded_when_marked_manual(): void
    {
        $o = $this->paidOrder();
        $p = Payment::where('order_id', $o)->firstOrFail();
        // Pretend the money came in by M-Pesa, whose plugin cannot refund by itself.
        $p->update(['plugin_id' => 'mpesa-daraja', 'method' => 'mobile_money', 'tender_label' => 'M-Pesa']);
        $this->refund(['payment_id' => $p->id, 'amount' => 1, 'reason' => 'wrong order'])->assertStatus(422)->assertJsonPath('code', 'REFUND_NOT_SUPPORTED');
        $r = $this->refund(['payment_id' => $p->id, 'amount' => 1, 'reason' => 'wrong order', 'manual' => true])->assertStatus(201);
        $this->assertTrue($r->json('refund.manual'));
        // A manual refund of M-Pesa money never touches the till.
        $this->assertSame('0.00', $this->signIn('Kerry')->getJson('/api/till')->json('shift.cash_refunds'));
    }

    public function test_the_same_idempotency_key_never_refunds_twice(): void
    {
        $o = $this->paidOrder();
        $p = Payment::where('order_id', $o)->firstOrFail();
        $h = ['Idempotency-Key' => 'refund-1'];
        $b = ['payment_id' => $p->id, 'amount' => 1, 'reason' => 'once only'];
        $this->signIn('Kerry')->withHeaders($h)->postJson('/api/refunds', $b)->assertStatus(201);
        $this->signIn('Kerry')->withHeaders($h)->postJson('/api/refunds', $b)->assertStatus(201);
        $this->assertSame(1, Refund::count());
    }

    // ------------------------------------------------------------ report

    public function test_the_payments_report_nets_refunds_by_method_and_cashier(): void
    {
        $o = $this->paidOrder();
        $this->paidOrder('James');
        $p = Payment::where('order_id', $o)->firstOrFail();
        $this->refund(['payment_id' => $p->id, 'amount' => 1, 'reason' => 'small refund'])->assertStatus(201);

        $r = $this->signIn('Kerry')->getJson('/api/reports/payments')->assertOk()->json('report');
        $this->assertSame('12.00', $r['sales']);
        $this->assertSame('1.00', $r['refunds']);
        $this->assertSame('11.00', $r['net']);
        $this->assertSame('11.00', $r['by_method'][0]['net']);
        $this->assertCount(2, $r['by_cashier']);
        $this->signIn('James')->getJson('/api/reports/payments')->assertStatus(403);
    }
}
