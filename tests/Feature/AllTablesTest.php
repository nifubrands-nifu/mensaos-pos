<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\RestaurantTable;

/** The live All Tables board and the shared top bar. */
class AllTablesTest extends PosApiTestCase
{
    private function openTable(string $as, RestaurantTable $t): int
    {
        $id = $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('o', true)])
            ->postJson('/api/orders/open', ['table_id' => $t->id, 'guest_count' => 2])->assertOk()->json('order_id');
        $cake = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $add = $this->signIn($as)->postJson("/api/orders/$id/items", ['item_id' => $cake, 'revision' => Order::findOrFail($id)->revision]);
        $this->assertSame(200, $add->status(), 'adding the item was refused: '.$add->getContent());

        return $id;
    }

    public function test_the_board_lists_each_waiters_tables_with_age_guests_total_and_a_summary(): void
    {
        $t = RestaurantTable::orderBy('id')->first();
        $id = $this->openTable('James', $t);

        $d = $this->signIn('Kerry')->getJson('/api/tables/all_tables')->assertOk();
        $james = collect($d->json('waiters'))->firstWhere('name', 'James');
        $o = collect($james['orders'])->firstWhere('order_id', $id);
        $this->assertSame($t->label, $o['table_label']);
        $this->assertSame(2, $o['guest_count']);
        $this->assertSame(1, $o['item_count']);
        $this->assertSame(0, $o['minutes_open']);
        $this->assertNull($o['tone']);
        $this->assertGreaterThan(0, $o['total']);
        $this->assertGreaterThanOrEqual(1, $d->json('summary.tables'));
        $this->assertSame(config('pos.currency_symbol'), $d->json('currency_symbol'));
    }

    public function test_printing_the_bill_turns_the_table_gold_on_the_board(): void
    {
        $t = RestaurantTable::orderBy('id')->first();
        $id = $this->openTable('James', $t);
        $rev = Order::findOrFail($id)->revision;
        $this->signIn('James')->withHeaders(['Idempotency-Key' => uniqid('b', true)])->postJson("/api/orders/$id/guest-bill", ['revision' => $rev])->assertOk();

        $d = $this->signIn('James')->getJson('/api/tables/all_tables')->assertOk();
        $o = collect(collect($d->json('waiters'))->firstWhere('name', 'James')['orders'])->firstWhere('order_id', $id);
        $this->assertSame('gold', $o['tone']);
        $this->assertGreaterThanOrEqual(1, $d->json('summary.billed'));
    }

    public function test_the_board_is_not_a_prototype_any_more(): void
    {
        $js = file_get_contents(public_path('assets/js/all-tables.js'));
        $this->assertStringNotContainsString('LOCAL_WAITERS', $js);
        $this->assertStringNotContainsString('nextTableNumber', $js);
        $this->assertStringContainsString("api('GET', 'api/tables/all_tables')", $js);

        $html = file_get_contents(resource_path('pages/all-tables.html'));
        $this->assertStringNotContainsString('€ 300.00', $html);
        $this->assertStringNotContainsString('05.03.2026', $html);
        foreach (['actOpen', 'actPay', 'actBill', 'actVoid', 'actTransfer', 'summary', 'sel'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id);
        }
        foreach (['all-tables', 'by-waiter', 'tabs', 'take-out-orders', 'dine-in'] as $page) {
            $this->assertStringContainsString('core/floor-chrome.js', file_get_contents(resource_path("pages/$page.html")), $page);
        }
    }

    public function test_all_four_floor_screens_share_the_same_order_buttons(): void
    {
        foreach (['all-tables', 'by-waiter', 'tabs', 'take-out-orders'] as $page) {
            $html = file_get_contents(resource_path("pages/$page.html"));
            foreach (['actOpen', 'actPay', 'actBill', 'actVoid', 'actTransfer'] as $id) {
                $this->assertStringContainsString('id="'.$id.'"', $html, "$page $id");
            }
            $this->assertStringContainsString('core/order-actions.js', $html, $page);
            $this->assertStringNotContainsString('Pay to Waiter', $html, $page);
        }
        $os = file_get_contents(public_path('assets/js/order-screen.js'));
        $this->assertStringContainsString("get('pay') === '1'", $os);
    }

    public function test_order_screen_search_opens_the_product_search_modal(): void
    {
        $html = file_get_contents(resource_path('pages/order-screen.html'));
        $this->assertStringContainsString('id="menuSearchBtn"', $html);
        $this->assertStringContainsString('core/product-search.js', $html);
        $this->assertStringNotContainsString('not wired up', $html);
        $this->assertStringContainsString('ProductSearch.open', file_get_contents(public_path('assets/js/order-screen.js')));
    }

    public function test_by_waiter_tabs_and_takeout_are_live_with_no_demo_data(): void
    {
        foreach (['by-waiter', 'tabs', 'take-out-orders'] as $page) {
            $js = file_get_contents(public_path("assets/js/$page.js"));
            $this->assertStringContainsString('WaiterBoard.start', $js, $page);
            foreach (['LOCAL_WAITERS', 'Kidney Pie', 'Jamie Rivera', 'nextTableNumber', 'usingLiveData', 'alert('] as $demo) {
                $this->assertStringNotContainsString($demo, $js, "$page $demo");
            }
            $html = file_get_contents(resource_path("pages/$page.html"));
            $this->assertStringContainsString('core/waiter-board.js', $html, $page);
        }
        $board = file_get_contents(public_path('assets/js/core/waiter-board.js'));
        $this->assertStringContainsString('setInterval', $board);
        $this->assertStringContainsString('Try again', $board);
    }

    public function test_the_three_card_lists_carry_tone_guests_item_count_and_the_waiter(): void
    {
        $t = RestaurantTable::orderBy('id')->first();
        $id = $this->openTable('James', $t);
        $this->signIn('James')->postJson("/api/orders/$id/fire", ['revision' => Order::findOrFail($id)->revision])->assertOk();
        $this->signIn('James')->withHeaders(['Idempotency-Key' => uniqid('g', true)])->postJson("/api/orders/$id/guest-bill", ['revision' => Order::findOrFail($id)->revision])->assertOk();

        $row = collect($this->signIn('Kerry')->getJson('/api/tables/by_waiter')->assertOk()->json('waiters'))->firstWhere('name', 'James')['orders'][0];
        $this->assertSame('gold', $row['tone']);
        $this->assertSame(2, $row['guest_count']);
        $this->assertSame(1, $row['item_count']);
        $this->assertSame($this->staff('James')->id, $row['waiter_id']);

        $tab = $this->signIn('James')->withHeaders(['Idempotency-Key' => uniqid('t', true)])->postJson('/api/tabs/create', ['tab_name' => 'live-tab', 'guest_count' => 1])->json('order_id');
        $list = collect($this->signIn('James')->getJson('/api/tabs/list')->json('waiters'))->firstWhere('name', 'James')['tabs'];
        $this->assertSame($tab, collect($list)->firstWhere('tab_name', 'live-tab')['order_id']);
        $this->assertArrayHasKey('tone', $list[0]);
        $this->assertArrayHasKey('item_count', $list[0]);
    }

    public function test_pages_are_served_with_the_venue_currency_and_no_screen_hard_codes_euros(): void
    {
        config(['pos.currency_symbol' => 'KSh']);
        $this->get('/all-tables')->assertOk()->assertSee('window.POS=', false)->assertSee('KSh', false);
        foreach (glob(public_path('assets/js/*.js')) as $f) {
            $this->assertStringNotContainsString('€', file_get_contents($f), basename($f));
        }
    }

    public function test_the_shared_top_bar_reads_the_till_and_reports_the_currency(): void
    {
        $this->signIn('Kerry')->getJson('/api/till')->assertOk()->assertJsonPath('currency_symbol', config('pos.currency_symbol'));
    }
}
