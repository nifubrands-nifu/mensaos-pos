<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\HouseAccount;
use App\Models\Order;
use App\Models\TillShift;
use App\Models\TillShiftCount;
use App\Services\Service\HouseAccountService;
use Illuminate\Support\Facades\DB;

/** Closing a till: a blind count with up to three entries, then exact, shortage (to the cashier) or surplus (to money to be accounted for). */
class TillCountTest extends PosApiTestCase
{
    private function sale(string $as = 'Kerry'): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();
        $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash'])->assertStatus(201);

        return $o;
    }

    private function close(float $amount, string $as = 'Kerry', array $extra = [])
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('c', true)])->postJson('/api/till/close', ['counted_cash' => $amount] + $extra);
    }

    public function test_a_cashier_never_sees_the_expected_cash_but_a_manager_does(): void
    {
        $this->sale();
        $this->assertNull($this->signIn('James')->getJson('/api/till')->assertOk()->json('shift.expected_cash'));
        $this->assertSame('6.00', $this->signIn('Kerry')->getJson('/api/till')->json('shift.expected_cash'));
        $this->assertNull($this->signIn('James')->withHeaders(['Idempotency-Key' => uniqid('d', true)])->postJson('/api/till/deposit', ['amount' => 5, 'authorizer_pin' => '1234'])->json('shift.expected_cash'));
    }

    public function test_a_matching_count_closes_at_once_as_exact_with_no_entries_posted(): void
    {
        $this->sale();
        $r = $this->close(6)->assertOk();
        $this->assertTrue($r->json('shift.closed'));
        $this->assertSame('exact', $r->json('shift.count_result'));
        $this->assertSame(1, $r->json('shift.count_attempts'));
        $this->assertSame(0, DB::table('house_account_entries')->count());
    }

    public function test_a_wrong_count_is_refused_twice_without_saying_by_how_much_and_the_third_is_final(): void
    {
        $this->sale();
        $a = $this->close(4)->assertOk();
        $this->assertTrue($a->json('recount'));
        $this->assertSame(2, $a->json('attempts_left'));
        $this->assertStringContainsString('does not match', $a->json('message'));
        $this->assertStringNotContainsString('6.00', json_encode($a->json()), 'the answer never reveals the expected cash');
        $this->assertSame('open', TillShift::where('cashier_id', $this->staff('Kerry')->id)->value('status'));
        $b = $this->close(4.5)->assertOk();
        $this->assertSame(1, $b->json('attempts_left'));
        $this->assertStringContainsString('last entry', $b->json('message'));
        $c = $this->close(5)->assertOk();
        $this->assertTrue($c->json('shift.closed'));
        $this->assertSame('short', $c->json('shift.count_result'));
        $this->assertSame('-1.00', $c->json('shift.variance'));
        $this->assertSame(['4.00', '4.50', '5.00'], array_column($c->json('shift.counts'), 'amount'));
        $this->assertSame(3, TillShiftCount::count());
    }

    public function test_a_later_entry_can_match_and_the_earlier_misses_are_kept_on_the_record(): void
    {
        $this->sale();
        $this->close(9)->assertOk();
        $r = $this->close(6)->assertOk();
        $this->assertSame('exact', $r->json('shift.count_result'));
        $this->assertSame(2, $r->json('shift.count_attempts'));
        $this->assertSame(['9.00', '6.00'], array_column($r->json('shift.counts'), 'amount'));
    }

    public function test_a_shortage_goes_on_the_cashiers_staff_account_at_once(): void
    {
        $this->sale();
        $this->close(5);
        $this->close(5);
        $r = $this->close(5)->assertOk();
        $this->assertSame('short', $r->json('shift.count_result'));
        $acct = HouseAccount::where('kind', 'staff')->where('staff_id', $this->staff('Kerry')->id)->firstOrFail();
        $this->assertSame(100, HouseAccountService::balanceCents($acct->id));
        $this->assertDatabaseHas('house_account_entries', ['account_id' => $acct->id, 'type' => 'charge', 'amount' => 1.00, 'order_id' => null]);
        $this->assertSame(1, (int) DB::table('till_shifts')->where('count_result', 'short')->count());
        $this->assertDatabaseHas('audit_log', ['event_type' => 'till_shortage_charged']);
    }

    public function test_a_surplus_goes_to_money_to_be_accounted_for(): void
    {
        $this->sale();
        foreach ([8, 8, 8] as $n) {
            $r = $this->close($n)->assertOk();
        }
        $this->assertSame('over', $r->json('shift.count_result'));
        $this->assertSame('2.00', $r->json('shift.variance'));
        $acct = HouseAccount::where('kind', 'surplus')->firstOrFail();
        $this->assertSame('Money to be accounted for', $acct->name);
        $this->assertSame(200, HouseAccountService::balanceCents($acct->id));
        $this->assertDatabaseMissing('house_account_entries', ['account_id' => HouseAccount::where('kind', 'staff')->value('id') ?? 0, 'note' => 'Till shortage, shift #1']);
    }

    public function test_open_orders_still_stop_the_close_and_do_not_use_up_an_entry(): void
    {
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'x', 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->close(0)->assertStatus(409)->assertJsonPath('code', 'OPEN_ORDERS');
        $this->assertSame(0, TillShiftCount::count());
    }

    public function test_the_closing_event_for_the_back_office_carries_every_entry_and_the_result(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
        $this->sale();
        foreach ([5, 5, 5] as $n) {
            $this->close($n);
        }
        $p = json_decode(DB::table('sync_outbox')->where('type', 'shift.closed')->value('payload'), true);
        $this->assertSame('short', $p['count_result']);
        $this->assertSame(100, $p['shortage_cents']);
        $this->assertSame(0, $p['surplus_cents']);
        $this->assertSame([500, 500, 500], array_column($p['counts'], 'amount_cents'));
    }

    public function test_the_z_report_lists_every_entry_and_the_verdict(): void
    {
        $this->sale();
        $this->close(5);
        $this->close(5.5);
        $this->close(5.75);
        $id = TillShift::where('cashier_id', $this->staff('Kerry')->id)->value('id');
        $body = $this->signIn('Kerry')->getJson('/api/reports/run/shift_total?'.http_build_query(['scope' => 'shift', 'shift_id' => $id]))->assertOk()->json('report');
        $t = collect($body['tables'])->firstWhere('title', 'Cash count at closing');
        $this->assertNotNull($t, 'the Z report has a cash count section');
        $this->assertSame([5.0, 5.5, 5.75], array_column($t['rows'], 'amount'));
        $this->assertStringContainsString('3 entries', $t['note']);
        $this->assertStringContainsString('SHORTAGE 0.25', $t['note']);
    }

    public function test_a_back_office_write_off_clears_the_cashiers_shortage_once(): void
    {
        $this->sale();
        $this->close(5);
        $this->close(5);
        $this->close(5);
        $shift = TillShift::where('cashier_id', $this->staff('Kerry')->id)->firstOrFail();
        $svc = app(HouseAccountService::class);
        $acct = HouseAccount::where('kind', 'staff')->firstOrFail();
        $this->assertSame(100, HouseAccountService::balanceCents($acct->id));
        $this->assertTrue($svc->applyBackOfficeWriteOff(7, $shift->id, 100));
        $this->assertFalse($svc->applyBackOfficeWriteOff(7, $shift->id, 100), 'the same decision does nothing the second time');
        $this->assertSame(0, HouseAccountService::balanceCents($acct->id));
        $this->assertDatabaseHas('house_account_entries', ['account_id' => $acct->id, 'type' => 'repayment', 'method' => 'writeoff']);
    }
}
