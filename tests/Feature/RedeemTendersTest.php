<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Sync\SyncConfig;
use App\Services\Sync\SyncState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Vouchers, coupons and loyalty points are payment types; the till takes their value and the guest pays any remainder another way. */
class RedeemTendersTest extends PosApiTestCase
{
    protected bool $openTills = true;

    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    private function types(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
        $row = fn ($c, $n, $d) => ['code' => $c, 'name' => $n, 'data' => $d, 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['payment_type' => [
            $row('CASH', 'Cash', ['family' => 'cash', 'plugin_id' => 'cash']),
            $row('VOUCHER', 'Ticket voucher', ['family' => 'voucher', 'redeem' => 'voucher']),
            $row('COUPON', 'Coupon', ['family' => 'voucher', 'redeem' => 'coupon']),
            $row('POINTS', 'Loyalty points', ['family' => 'other', 'redeem' => 'points']),
        ]]]);
        SyncConfig::forget();
    }

    /** An open order with a 6.00 lemon cake on it. */
    private function order(): int
    {
        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'T'.uniqid(), 'guest_count' => 2])->assertOk()->json('order_id');
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        return $o;
    }

    public function test_the_tenders_list_marks_what_each_one_spends(): void
    {
        $this->types();
        $t = collect($this->signIn('Kerry')->getJson('/api/orders/'.$this->order().'/payments')->json('tenders'))->keyBy('plugin_id');
        $this->assertSame('voucher', $t['manual:VOUCHER']['redeem']);
        $this->assertSame('points', $t['manual:POINTS']['redeem']);
        $this->assertNull($t['manual:CASH']['redeem'] ?? null);
    }

    public function test_a_small_voucher_pays_part_and_cash_pays_the_rest(): void
    {
        $this->types();
        Http::fake([
            'bo.test/api/v1/sync/tickets/voucher/redeem' => Http::response(['ok' => true, 'voucher' => ['left_cents' => 0]]),
            'bo.test/api/v1/sync/tickets/voucher/TK1' => Http::response(['ok' => true, 'voucher' => ['code' => 'TK1', 'state' => 'ok', 'left_cents' => 400, 'value_cents' => 1500]]),
        ]);
        $o = $this->order();
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:VOUCHER', 'fields' => ['reference' => 'TK1']])->assertStatus(201);
        $p = Payment::where('order_id', $o)->firstOrFail();
        $this->assertSame('4.00', number_format((float) $p->amount, 2, '.', ''));   // the voucher's value, not the whole bill
        $this->assertNotSame('closed', Order::findOrFail($o)->status);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'tickets/voucher/redeem') && $r['cents'] === 400);

        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'cash'])->assertStatus(201);
        $this->assertSame(600, Payment::paidCents($o));
    }

    public function test_a_voucher_that_is_spent_or_unknown_is_refused(): void
    {
        $this->types();
        Http::fake(['bo.test/*' => Http::response(['ok' => true, 'voucher' => ['code' => 'TK2', 'state' => 'spent', 'left_cents' => 0]])]);
        $o = $this->order();
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:VOUCHER', 'fields' => ['reference' => 'TK2']])->assertStatus(422);
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:VOUCHER', 'fields' => []])->assertStatus(422);
        $this->assertSame(0, Payment::where('order_id', $o)->count());
    }

    public function test_a_coupon_pays_its_value_and_a_single_use_coupon_cannot_be_reused(): void
    {
        $this->types();
        Coupon::create(['number' => 'C500', 'name' => 'Five hundred off', 'mode' => 'fixed', 'value' => 5, 'stackable' => true, 'is_active' => true, 'max_uses' => 1]);
        $o = $this->order();
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:COUPON', 'fields' => ['reference' => 'C500']])->assertStatus(201);
        $this->assertSame(500, Payment::paidCents($o));
        $o2 = $this->order();
        $this->h_call('POST', "/api/orders/$o2/payments", ['plugin_id' => 'manual:COUPON', 'fields' => ['reference' => 'C500']])->assertStatus(409);
        $this->h_call('POST', "/api/orders/$o2/payments", ['plugin_id' => 'manual:COUPON', 'fields' => ['reference' => 'NOPE']])->assertStatus(422);
    }

    public function test_points_are_spent_at_the_back_office_value(): void
    {
        $this->types();
        Http::fake([
            'bo.test/api/v1/sync/loyalty/redeem' => Http::response(['ok' => true, 'points' => 4, 'value_cents' => 400, 'balance' => 6]),
            'bo.test/api/v1/sync/loyalty/0712000111' => Http::response(['ok' => true, 'status' => 'active', 'points' => 10, 'point_value_cents' => 100, 'min_redeem_points' => 1]),
        ]);
        $o = $this->order();
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:POINTS', 'fields' => ['reference' => '0712000111'], 'amount' => '4.00'])->assertStatus(201);
        $this->assertSame(400, Payment::paidCents($o));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'loyalty/redeem') && $r['points'] === 4);

        $this->h_call('GET', '/api/redeem/check?plugin_id=manual:POINTS&ref=0712000111&balance=2.00')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_ticket_sales_at_the_till_are_counted_in_the_shift(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
        Http::fake(['bo.test/api/v1/sync/tickets/sell' => Http::response(['ok' => true, 'order' => ['number' => 'TKO-1', 'total_cents' => 300000, 'method' => 'cash', 'whatsapp' => 'queued', 'pdf' => 'https://bo.test/x'], 'event' => ['name' => 'Wine tasting', 'starts_at' => now()->toIso8601String()], 'lines' => [], 'codes' => ['A', 'B']])]);
        $before = $this->signIn('Kerry')->getJson('/api/till')->json('shift.expected_cash');
        $this->h_call('POST', '/api/tickets/sell', ['event_id' => 1, 'qty' => [1 => 2], 'method' => 'cash'])->assertOk();
        $this->h_call('POST', '/api/tickets/sell', ['event_id' => 1, 'qty' => [1 => 2], 'method' => 'cash'])->assertOk();   // the same order again does not count twice
        $this->assertSame(1, DB::table('shift_ticket_sales')->count());
        $after = $this->signIn('Kerry')->getJson('/api/till')->json('shift.expected_cash');
        $this->assertEqualsWithDelta((float) str_replace(',', '', $before) + 3000.0, (float) str_replace(',', '', $after), 0.01);
    }
}
