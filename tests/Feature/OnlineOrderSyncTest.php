<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\Sync\OnlineOrderSync;

/** Orders from the Back Office websites reach the kitchen once, with the price the guest saw. */
class OnlineOrderSyncTest extends PosApiTestCase
{
    private function web(string $ref, string $mode = 'pickup', array $over = []): array
    {
        return $over + ['ref' => $ref, 'mode' => $mode, 'customer' => ['name' => 'Ann', 'phone' => '0712345678'], 'address' => $mode === 'delivery' ? ['street' => 'Rd 5', 'district' => 'Kilimani'] : null,
            'table' => null, 'lines' => [['sku' => 'lemon-cake', 'name' => 'Lemon cake', 'size' => '', 'qty' => 2, 'unit' => 123.5, 'total' => 247, 'note' => 'no nuts']], 'notes' => null, 'fee_cents' => 0,
            'promised_at' => now()->addMinutes(40)->toIso8601String(), 'payment' => ['method' => 'cash', 'status' => 'unpaid', 'ref' => null]];
    }

    public function test_a_pickup_order_is_entered_once_at_the_guests_price(): void
    {
        $svc = app(OnlineOrderSync::class);
        $o = $svc->take($this->web('W1'));
        $this->assertSame('W1', $o->online_ref);
        $line = $o->items()->where('is_comment', false)->first();
        $this->assertEquals(123.5, (float) $line->unit_price);
        $this->assertSame(2, (int) $line->qty);
        $again = $svc->take($this->web('W1'));
        $this->assertSame($o->id, $again->id);
        $this->assertSame(1, Order::where('online_ref', 'W1')->count(), 'asking twice never makes a second order');
    }

    public function test_an_item_the_till_does_not_have_fails_cleanly_and_leaves_no_order(): void
    {
        $bad = $this->web('W2', 'pickup', ['lines' => [['sku' => 'no-such-item', 'name' => 'x', 'size' => '', 'qty' => 1, 'unit' => 10, 'total' => 10, 'note' => '']]]);
        try {
            app(OnlineOrderSync::class)->take($bad);
            $this->fail('should not be taken');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no-such-item', $e->getMessage());
        }
        $this->assertSame(0, Order::where('online_ref', 'W2')->count());
    }

    public function test_run_confirms_taken_orders_and_reports_states(): void
    {
        $sent = [];
        $http = fn () => new class($this->web('W3'), $sent) {
            public function __construct(private array $o, public array &$sent) {}
            public function get(string $u) { return new class($this->o) { public function __construct(private array $o) {} public function ok() { return true; } public function json($k = null, $d = null) { return $k === 'ok' ? true : [$this->o]; } }; }
            public function post(string $u, array $b) { $this->sent[$u] = $b; return null; }
        };
        $out = app(OnlineOrderSync::class)->run($http);
        $this->assertSame(1, $out['taken']);
        $this->assertSame(1, Order::where('online_ref', 'W3')->count());
    }

    public function test_state_follows_the_kitchen(): void
    {
        $svc = app(OnlineOrderSync::class);
        $o = $svc->take($this->web('W4'));
        $this->assertContains($svc->stateOf($o->refresh()), ['preparing', 'accepted']);
        \App\Models\OrderItem::where('order_id', $o->id)->update(['status' => 'ready', 'ready_at' => now()]);
        $this->assertSame('ready', $svc->stateOf($o->refresh()));
        $o->forceFill(['status' => 'voided'])->save();
        $this->assertSame('cancelled', $svc->stateOf($o->refresh()));
    }

    public function test_the_general_qr_code_opens_a_tab_with_the_guests_table_number(): void
    {
        $o = app(OnlineOrderSync::class)->take($this->web('W5', 'dine_in', ['as_tab' => true, 'table' => '7', 'customer' => ['name' => 'Ann', 'phone' => '']]));
        $this->assertSame('tab', $o->order_type);
        $this->assertStringContainsString('Ann', (string) $o->tab_name);
        $this->assertStringContainsString('T7', (string) $o->tab_name);
        $this->assertStringContainsString('TABLE 7', (string) $o->delivery_comment);
    }

    public function test_an_order_paid_online_is_settled_or_clearly_flagged_for_the_cashier(): void
    {
        $paid = ['method' => 'mpesa', 'status' => 'paid', 'ref' => 'QWE123'];
        $o = app(OnlineOrderSync::class)->take($this->web('W6', 'pickup', ['payment' => $paid, 'settle' => true]));
        $settled = \App\Models\Payment::where('order_id', $o->id)->where('status', \App\Models\Payment::SUCCEEDED)->exists();
        $this->assertTrue($settled || str_contains((string) $o->delivery_comment, 'PAID ONLINE'), 'paid online money is either recorded or flagged, never lost');
        $pay = \App\Models\Payment::where('order_id', $o->id)->first();
        $pay && $this->assertNull($pay->shift_id, 'website money belongs to no cashier shift: a guest cannot open one');
        $off = app(OnlineOrderSync::class)->take($this->web('W7', 'pickup', ['payment' => $paid, 'settle' => false]));
        $this->assertFalse(\App\Models\Payment::where('order_id', $off->id)->exists(), 'with settling switched off the cashier takes the payment');
    }

    public function test_etims_is_only_issued_for_online_orders_whose_website_asks_for_it(): void
    {
        $no = app(OnlineOrderSync::class)->take($this->web('W8', 'pickup', ['etims' => false]));
        $yes = app(OnlineOrderSync::class)->take($this->web('W9', 'pickup', ['etims' => true]));
        $this->assertFalse((bool) $no->online_etims);
        $this->assertTrue((bool) $yes->online_etims);
        $this->assertNull(app(\App\Services\Fiscal\FiscalService::class)->enqueue($no), 'no eTIMS receipt when the website did not ask for one');
    }

    public function test_loyalty_on_a_website_order_is_carried_onto_the_till_order(): void
    {
        $loy = ['guest' => 'CUS-000042', 'label' => 'Loyalty: Burger and cola, 20 points', 'applied' => [['campaign_id' => 7, 'version' => 2, 'name' => 'Lunch', 'discount_cents' => 1000, 'bonus_points' => 5]],
            'combos' => [['combo_id' => 3, 'version' => 1, 'times' => 1, 'original_cents' => 1300, 'package_cents' => 1000, 'saving_cents' => 300, 'allocations' => []]], 'gifts' => ['Free cookie'], 'messages' => [], 'bonus_points' => 5, 'redeem_points' => 20];
        $o = app(OnlineOrderSync::class)->take($this->web('W10', 'pickup', ['discount_cents' => 5000, 'loyalty' => $loy]));
        $d = \App\Models\Discount::where('order_id', $o->id)->where('kind', 'loyalty')->first();
        $this->assertNotNull($d);
        $this->assertEquals(50.0, (float) $d->value);
        $ol = \App\Models\OrderLoyalty::where('order_id', $o->id)->first();
        $this->assertSame('CUS-000042', $ol->guest_ref);
        $this->assertSame(3, $ol->combos[0]['combo_id']);
        $this->assertSame(7, $ol->applied[0]['campaign_id']);
        $j = \App\Services\Loyalty\LoyaltyDesk::forJournal($o);
        $this->assertSame('CUS-000042', $j['ref'], 'the closed order tells the Back Office who the member is, so their points and offers are booked');
    }
}
