<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tip;

/** Phase 17b: tips and charitable contributions, and report 054. */
class TipsTest extends PosApiTestCase
{
    private function paidOrder(string $as = 'Kerry'): array
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => 'tip-tab', 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);

        return [$o, Payment::where('order_id', $o)->firstOrFail()];
    }

    private function tip(int $o, array $body, string $as = 'Kerry', ?string $key = null)
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => $key ?? uniqid('t', true)])->postJson("/api/orders/$o/tips", $body);
    }

    public function test_tip_is_recorded_against_a_payment_and_does_not_change_the_bill(): void
    {
        [$o, $p] = $this->paidOrder();
        $before = Payment::paidCents($o);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '0.50'])->assertStatus(201)->assertJsonPath('tips.0.amount', '0.50');
        $this->assertSame($before, Payment::paidCents($o));
        $row = Tip::firstOrFail();
        $this->assertSame($p->method, $row->method);
        $this->assertSame($p->shift_id, $row->shift_id);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'tip_recorded', 'order_id' => $o]);
    }

    public function test_validation_and_idempotency(): void
    {
        [$o, $p] = $this->paidOrder();
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'gift', 'amount' => '1.00'])->assertStatus(422);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '0'])->assertStatus(422);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '-3'])->assertStatus(422);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '1.234'])->assertStatus(422);
        $this->tip($o, ['payment_id' => 999999, 'kind' => 'tip', 'amount' => '1.00'])->assertStatus(422);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '99999'])->assertStatus(422)->assertJsonPath('code', 'TIP_TOO_LARGE');
        $this->assertSame(0, Tip::count());
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'charity', 'amount' => '0.10'], 'Kerry', 'same-key')->assertStatus(201);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'charity', 'amount' => '0.10'], 'Kerry', 'same-key');
        $this->assertSame(1, Tip::count());
    }

    public function test_another_waiter_cannot_tip_or_see_someone_elses_order_and_cancel_needs_a_reason(): void
    {
        [$o, $p] = $this->paidOrder('Kerry');
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '0.50'], 'James')->assertStatus(403);
        $this->signIn('James')->getJson("/api/orders/$o/tips")->assertStatus(403);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '0.50'])->assertStatus(201);
        $id = Tip::firstOrFail()->id;
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid()])->postJson("/api/orders/$o/tips/$id/cancel", ['reason' => ''])->assertStatus(422);
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid()])->postJson("/api/orders/$o/tips/$id/cancel", ['reason' => 'Typed wrong'])->assertOk()->assertJsonPath('tips.0.cancelled', true);
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid()])->postJson("/api/orders/$o/tips/$id/cancel", ['reason' => 'again'])->assertStatus(409);
    }

    public function test_report_054_groups_by_payment_type_with_a_total_and_skips_cancelled(): void
    {
        [$o, $p] = $this->paidOrder();
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '0.30'])->assertStatus(201);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'charity', 'amount' => '0.20'])->assertStatus(201);
        $this->tip($o, ['payment_id' => $p->id, 'kind' => 'tip', 'amount' => '0.10'])->assertStatus(201);
        $gone = Tip::where('amount', '0.10')->firstOrFail();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid()])->postJson("/api/orders/$o/tips/{$gone->id}/cancel", ['reason' => 'mistake'])->assertOk();

        $r = $this->signIn('Kerry')->getJson('/api/reports/run/tips?scope=today')->assertOk()->assertJsonPath('report.code', '054')->json('report');
        $t = $r['tables'][0];
        $this->assertCount(1, $t['rows']);
        $this->assertSame(0.3, $t['rows'][0]['tips']);
        $this->assertSame(0.2, $t['rows'][0]['charity']);
        $this->assertSame('TOTAL', $t['totals']['name']);
        $this->assertSame(0.5, $t['totals']['total']);
    }
}
