<?php

namespace Tests\Feature;

use App\Models\Discount;
use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderLoyalty;
use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** The loyalty plugin: the till asks the Back Office (faked here), never decides a reward itself. */
class LoyaltyPluginTest extends PosApiTestCase
{
    private function order(): int
    {
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();

        return $o;
    }

    private function enable(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'tok']);
        $m = app(PluginManager::class);
        $m->setEnabled(Plugin::findOrFail('mensaos-loyalty')->refresh(), true);
        Cache::flush();
    }

    private function fakeBo(): void
    {
        Http::fake([
            'bo.test/api/v1/sync/loyalty/identify' => Http::response(['ok' => true, 'guest' => ['ref' => 'C-1', 'name' => 'Amina O.', 'points' => 120, 'worth_cents' => 1200, 'tier' => 'Silver', 'status' => 'active']]),
            'bo.test/api/v1/sync/loyalty/quote' => Http::response(['ok' => true, 'offers' => [['campaign_id' => 5, 'version' => 2, 'name' => 'Ten off', 'discount_cents' => 60, 'bonus_points' => 3]], 'discount_cents' => 60, 'bonus_points' => 3, 'gifts' => [], 'messages' => []]),
        ]);
    }

    public function test_the_plugin_is_installed_but_off_by_default(): void
    {
        $this->assertFalse(Plugin::findOrFail('mensaos-loyalty')->enabled);
        $this->assertSame('loyalty', Plugin::findOrFail('mensaos-loyalty')->type);
    }

    public function test_identify_then_offers_become_one_loyalty_discount_row(): void
    {
        $this->enable();
        $this->fakeBo();
        $o = $this->order();
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/identify", ['token' => 'MOS1ABCDEFGHIJKLMNOP', 'revision' => Order::findOrFail($o)->revision])->assertOk()->assertJsonPath('loyalty.guest', 'Amina O.');
        $row = Discount::where('order_id', $o)->where('kind', 'loyalty')->firstOrFail();
        $this->assertEquals(0.60, $row->value);
        $this->assertSame('C-1', OrderLoyalty::where('order_id', $o)->value('guest_ref'));
        // Applying again replaces, it never stacks.
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/apply", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->assertSame(1, Discount::where('order_id', $o)->where('kind', 'loyalty')->count());
    }

    public function test_an_unreachable_back_office_gives_a_readable_refusal_and_changes_nothing(): void
    {
        $this->enable();
        Http::fake(['bo.test/*' => Http::response('', 500)]);
        $o = $this->order();
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/identify", ['token' => 'MOS1ABCDEFGHIJKLMNOP', 'revision' => Order::findOrFail($o)->revision])->assertStatus(502);
        $this->assertSame(0, OrderLoyalty::count());
    }

    public function test_loyalty_is_refused_while_the_plugin_is_off(): void
    {
        $o = $this->order();
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/identify", ['token' => 'MOS1ABCDEFGHIJKLMNOP', 'revision' => Order::findOrFail($o)->revision])->assertStatus(409);
    }

    private function fakeBoRich(): void
    {
        Http::fake([
            'bo.test/api/v1/sync/loyalty/identify' => Http::response(['ok' => true, 'guest' => ['ref' => 'C-1', 'name' => 'Amina O.', 'points' => 120, 'worth_cents' => 1200, 'tier' => null, 'status' => 'active']]),
            'bo.test/api/v1/sync/gift-cards/*' => Http::response(['ok' => true, 'status' => 'active', 'series' => 'xmas', 'balance_cents' => 5000]),
            'bo.test/api/v1/sync/loyalty/quote' => Http::response(['ok' => true, 'offers' => [['campaign_id' => 7, 'version' => 1, 'name' => 'Terrace fee', 'discount_cents' => 0, 'surcharge_cents' => 100, 'bonus_points' => 0]], 'discount_cents' => 0, 'surcharge_cents' => 100, 'custom_discount_percent' => 15, 'bonus_points' => 0, 'gifts' => [], 'messages' => []]),
        ]);
    }

    public function test_a_campaign_surcharge_is_added_with_sign_plus_and_rebuilt_not_stacked(): void
    {
        $this->enable();
        $this->fakeBoRich();
        $o = $this->order();
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/identify", ['token' => 'MOS1ABCDEFGHIJKLMNOP', 'revision' => Order::findOrFail($o)->revision])->assertOk()->assertJsonPath('loyalty.surcharge_cents', 100);
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/apply", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $rows = Discount::where('order_id', $o)->where('kind', 'loyalty')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]->sign);
        $this->assertEquals(1.00, $rows[0]->value);
    }

    public function test_custom_discount_stays_within_the_allowance_and_needs_a_reason(): void
    {
        $this->enable();
        $this->fakeBoRich();
        $o = $this->order();
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/identify", ['token' => 'MOS1ABCDEFGHIJKLMNOP', 'revision' => Order::findOrFail($o)->revision])->assertOk()->assertJson(['loyalty' => ['custom_allowance' => 15]]);
        $go = fn (array $b) => $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/custom-discount", $b + ['revision' => Order::findOrFail($o)->revision]);
        $go(['percent' => 20, 'reason' => 'Regular guest'])->assertStatus(422)->assertJsonPath('code', 'ABOVE_ALLOWANCE');
        $go(['percent' => 10, 'reason' => 'x'])->assertStatus(422);
        $go(['percent' => 10, 'reason' => 'Regular guest'])->assertOk();
        $go(['percent' => 5, 'reason' => 'Regular guest'])->assertOk();
        $rows = Discount::where('order_id', $o)->where('kind', 'custom')->get();
        $this->assertCount(1, $rows, 'a second custom discount replaces the first');
        $this->assertEquals(5.0, (float) $rows[0]->value);
    }

    public function test_gift_card_series_is_looked_up_and_sent_with_the_next_quote(): void
    {
        $this->enable();
        $this->fakeBoRich();
        $o = $this->order();
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/gift-card", ['number' => '1234567890', 'revision' => Order::findOrFail($o)->revision])->assertStatus(422)->assertJsonPath('code', 'GUEST_REQUIRED');
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/identify", ['token' => 'MOS1ABCDEFGHIJKLMNOP', 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('Kerry')->postJson("/api/orders/$o/loyalty/gift-card", ['number' => '1234567890', 'revision' => Order::findOrFail($o)->revision])->assertOk()->assertJsonPath('loyalty.gift_card_series', 'XMAS')->assertJsonPath('loyalty.gift_card_last4', '7890');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'loyalty/quote') && ($r['gift_card_series'] ?? null) === 'XMAS');
    }
}
