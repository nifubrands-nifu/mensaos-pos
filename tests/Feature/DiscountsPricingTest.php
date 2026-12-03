<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Catalog\Item;
use App\Models\Catalog\ItemPrice;
use App\Models\Catalog\PriceList;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\DiscountPreset;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;

/** Phase 7: one discount engine, stacking, flyers, service charge, rounding, guests' cards, price categories, price lists. */
class DiscountsPricingTest extends PosApiTestCase
{
    private function sku(string $sku): int
    {
        return Item::where('sku', $sku)->firstOrFail()->id;
    }

    private function h_call(int $orderId, string $method, string $path, array $body = [])
    {
        return $this->json($method, "/api/orders/$orderId$path", $body + ['revision' => Order::findOrFail($orderId)->revision]);
    }

    private function tab(string $as = 'Kerry', int $guests = 1): int
    {
        return $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => $guests])->assertOk()->json('order_id');
    }

    private function add(int $order, string $sku, array $extra = [])
    {
        return $this->h_call($order, 'POST', '/items', ['item_id' => $this->sku($sku)] + $extra);
    }

    private function preset(string $code): int
    {
        return DiscountPreset::where('code', $code)->firstOrFail()->id;
    }

    private function total(int $order): string
    {
        return (string) $this->signIn('Kerry')->getJson("/api/orders/$order")->json('order.totals.total');
    }

    private function line(int $order, string $name, int $nth = 0): int
    {
        return OrderItem::where('order_id', $order)->where('name', $name)->where('is_modifier', false)->orderBy('id')->get()[$nth]->id;
    }

    // ------------------------------------------------------------ the engine

    public function test_the_two_percentage_entry_is_stored_as_rows_and_totals_follow_them(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake')->assertOk();                                   // 6.00
        $r = $this->h_call($o, 'POST', '/adjustments', ['discount_pct' => 10, 'surcharge_pct' => 5])->assertOk();

        // 6.00 - 10% = 5.40, then 5% of 5.40 = 0.27.
        $this->assertSame('5.67', $r->json('order.totals.total'));
        $this->assertSame(10.0, (float) $r->json('order.discount_pct'));
        $this->assertSame(2, Discount::where('order_id', $o)->count());
        $this->assertSame(-1, Discount::where('order_id', $o)->where('type', 'percent')->orderBy('id')->first()->sign);
        $this->assertSame(1, Discount::where('order_id', $o)->orderByDesc('id')->first()->sign);   // a surcharge is a positive-signed row
    }

    public function test_percentage_discounts_stack_only_when_both_allow_it_but_cash_always_stacks(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake')->assertOk();
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('birthday')])->assertOk();
        $this->h_call($o, 'POST', '/discounts/coupon', ['number' => '100200'])->assertStatus(409)->assertJsonPath('code', 'DISCOUNT_NOT_STACKABLE');

        // The cash discount is flagged stackable, but the point is it never meets the percentage check at all.
        $r = $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('cash_off'), 'value' => 1])->assertOk();
        $this->assertSame('4.40', $r->json('order.totals.total'));                  // 6.00 - 10% - 1.00
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('cash_off'), 'value' => 1000])->assertOk();
        $this->assertSame('0.00', $this->total($o));                                 // a cash discount never takes the order below zero
    }

    public function test_a_non_stackable_cash_coupon_still_combines_with_a_percentage(): void
    {
        Coupon::create(['number' => 'CASH2', 'name' => 'Two off', 'mode' => 'fixed_amount', 'value' => 2, 'stackable' => false]);
        $o = $this->tab();
        $this->add($o, 'lemon-cake')->assertOk();
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('birthday')])->assertOk();
        $this->h_call($o, 'POST', '/discounts/coupon', ['number' => 'CASH2'])->assertOk();
        $this->assertSame('3.40', $this->total($o));                                 // 6.00 - 0.60 - 2.00
        $this->h_call($o, 'POST', '/discounts/coupon', ['number' => 'CASH2'])->assertStatus(409)->assertJsonPath('code', 'COUPON_ALREADY_APPLIED');
        $this->h_call($o, 'POST', '/discounts/coupon', ['number' => 'nope'])->assertStatus(422)->assertJsonPath('code', 'COUPON_INVALID');
    }

    public function test_waiters_discretion_discounts_one_item_and_marks_the_line(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake')->assertOk();                                   // 6.00
        $this->add($o, 'craft-ale')->assertOk();                                    // 4.00
        $cake = $this->line($o, 'Lemon Cake');
        $r = $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('discretion'), 'value' => 50, 'line_ids' => [$cake]])->assertOk();

        $this->assertSame('7.00', $r->json('order.totals.total'));
        $row = collect($r->json('order.items'))->firstWhere('id', $cake);
        $this->assertTrue($row['discounted']);
        $this->assertSame('3.00', $row['discount']);

        // No selection: the same discount falls back to the whole order.
        $o2 = $this->tab();
        $this->add($o2, 'lemon-cake');
        $this->add($o2, 'craft-ale');
        $this->assertSame('5.00', $this->h_call($o2, 'POST', '/discounts', ['preset_id' => $this->preset('discretion'), 'value' => 50])->json('order.totals.total'));

        // Ordinary presets refuse to target an item, and the discretion switch can turn the whole kind off.
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('birthday'), 'line_ids' => [$cake]])->assertStatus(422)->assertJsonPath('code', 'PRESET_ORDER_ONLY');
        config(['pos.discounts.item_choice_at_waiters_discretion' => false]);
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('discretion'), 'value' => 5, 'line_ids' => [$cake]])->assertStatus(422)->assertJsonPath('code', 'DISCRETIONARY_DISABLED');
    }

    public function test_a_line_discount_follows_the_item_when_a_serving_is_split(): void
    {
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'lemon-cake', ['qty' => 2])->assertOk();                     // 12.00
        $line = $this->line($o, 'Lemon Cake');
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('discretion'), 'value' => 50, 'line_ids' => [$line]])->assertOk();
        $this->h_call($o, 'POST', "/items/$line/split", ['mode' => 'guests'])->assertOk();

        $this->assertSame(2, Discount::where('order_id', $o)->whereNotNull('order_item_id')->count());
        $this->assertSame('6.00', $this->total($o));
    }

    public function test_flyers_need_two_items_each_and_free_the_cheapest(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake');
        $this->h_call($o, 'POST', '/discounts/flyer', ['count' => 1])->assertStatus(422)->assertJsonPath('code', 'FLYER_NOT_ENOUGH_ITEMS');

        $this->add($o, 'craft-ale');                                                // 6.00 + 4.00
        $r = $this->h_call($o, 'POST', '/discounts/flyer', ['count' => 1])->assertOk();
        $this->assertSame('6.00', $r->json('order.totals.total'));                  // the ale is free
        $ale = collect($r->json('order.items'))->firstWhere('name', 'Craft Ale');
        $this->assertTrue($ale['flyer']);
        $this->assertSame('FL', $r->json('order.adjustments.0.code'));

        $this->add($o, 'craft-ale', ['qty' => 2]);                                  // now four units
        $this->h_call($o, 'POST', '/discounts/flyer', ['count' => 2])->assertOk();    // a higher count replaces
        $this->assertSame(1, Discount::where('order_id', $o)->where('type', 'flyer')->count());
        $this->h_call($o, 'POST', '/discounts/flyer', ['count' => 1])->assertStatus(409)->assertJsonPath('code', 'FLYER_COUNT_LOWER');
    }

    // ------------------------------------------------------------ automatic rows

    public function test_service_charge_arrives_with_the_first_item_and_can_be_switched_or_refused(): void
    {
        config(['pos.discounts.service_charge.enabled' => true]);
        $ids = RestaurantTable::orderBy('id')->pluck('id')->all();
        $o = $this->signIn('Kerry')->postJson('/api/orders/open', ['table_id' => $ids[0], 'guest_count' => 1])->assertOk()->json('order_id');
        $this->assertSame(0, Discount::where('order_id', $o)->count());             // nothing until an item is added

        $r = $this->add($o, 'lemon-cake')->assertOk();                              // 6.00 + 12.5% = 0.75
        $this->assertSame('6.75', $r->json('order.totals.total'));
        $this->assertSame('service', $r->json('order.adjustments.0.kind'));

        $this->assertSame('6.60', $this->h_call($o, 'POST', '/service-charge', ['rate' => 10])->assertOk()->json('order.totals.total'));
        $this->h_call($o, 'POST', '/service-charge', ['rate' => 7])->assertStatus(422)->assertJsonPath('code', 'BAD_SERVICE_RATE');

        $this->h_call($o, 'POST', '/service-charge', ['rate' => null])->assertOk();    // service refused
        $this->add($o, 'craft-ale')->assertOk();
        $this->assertSame('10.00', $this->total($o));                                // and it stays refused

        // Tabs never get one.
        $t = $this->tab();
        $this->add($t, 'lemon-cake');
        $this->assertSame('6.00', $this->total($t));
    }

    public function test_rounding_in_the_guests_favour_is_a_system_row_nobody_can_delete(): void
    {
        config(['pos.discounts.rounding_in_guests_favour' => true]);
        $o = $this->tab();
        $r = $this->add($o, 'blackberry-wine')->assertOk();                         // 5.75 -> 5.00
        $this->assertSame('5.00', $r->json('order.totals.total'));
        $row = collect($r->json('order.adjustments'))->firstWhere('kind', 'rounding');
        $this->assertTrue($row['system']);
        $this->assertFalse($row['removable']);
        $this->assertSame('0.75', $row['amount']);

        $this->h_call($o, 'DELETE', '/discounts/'.$row['id'])->assertStatus(403)->assertJsonPath('code', 'SYSTEM_ADJUSTMENT');

        // It follows the order: with the item gone there is nothing to round.
        $line = $this->line($o, 'Blackberry Wine');
        $this->h_call($o, 'DELETE', "/items/$line")->assertOk();
        $this->assertSame(0, Discount::where('order_id', $o)->where('type', 'rounding')->count());
    }

    // ------------------------------------------------------------ guests' cards

    public function test_a_swiped_card_links_the_guest_and_applies_their_discount_until_removed(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake');
        $r = $this->h_call($o, 'POST', '/customer', ['card_number' => '1000000001', 'entry' => 'swipe'])->assertOk();
        $this->assertSame('5.40', $r->json('order.totals.total'));
        $this->assertSame('Rita Regular', $r->json('order.bindings.0.name'));
        $this->assertSame('card', $r->json('order.adjustments.0.kind'));

        // One guest per order unless multi-binding is switched on.
        $this->h_call($o, 'POST', '/customer', ['card_number' => '2000000002'])->assertStatus(409)->assertJsonPath('code', 'CUSTOMER_ALREADY_BOUND');

        $id = Customer::where('card_number', '1000000001')->value('id');
        $r = $this->h_call($o, 'DELETE', "/customer/$id")->assertOk();                 // removing the guest removes what hangs off them
        $this->assertSame('6.00', $r->json('order.totals.total'));
        $this->assertSame(0, Discount::where('order_id', $o)->count());
        $this->assertDatabaseHas('audit_log', ['event_type' => 'customer_bound', 'order_id' => $o]);
    }

    public function test_typed_card_numbers_need_f_idcn_and_some_cards_must_be_swiped(): void
    {
        $o = $this->tab('Kerry');
        $this->add($o, 'lemon-cake');
        $this->h_call($o, 'POST', '/customer', ['card_number' => '3000000003', 'entry' => 'typed'])->assertStatus(422)->assertJsonPath('code', 'CARD_SWIPE_REQUIRED');
        $this->h_call($o, 'POST', '/customer', ['card_number' => '1000000001', 'entry' => 'typed'])->assertOk();   // Kerry holds F_IDCN

        // A server has F_ID but not the guest-card permissions.
        $j = $this->tab('James');
        $this->add($j, 'lemon-cake');
        $this->h_call($j, 'POST', '/customer', ['card_number' => '1000000001'])->assertStatus(403);
        $this->h_call($j, 'POST', '/discounts', ['preset_id' => $this->preset('birthday')])->assertOk();

        // Lily holds F_IDGC only: typing needs a confirming PIN from someone with F_IDCN (Kerry, 1234).
        $this->staff('Lily')->permissions()->attach('F_IDGC');
        $l = $this->tab('Lily');
        $this->add($l, 'lemon-cake');
        $this->h_call($l, 'POST', '/customer', ['card_number' => '1000000001', 'entry' => 'typed'])->assertStatus(403)->assertJsonPath('required.1', 'F_IDCN');
        $this->h_call($l, 'POST', '/customer', ['card_number' => '1000000001', 'entry' => 'typed', 'authorizer_pin' => '1234'])->assertOk();
        $this->assertNotNull(AuditLog::where('event_type', 'discount_applied')->whereNotNull('authorizing_staff_id')->first());
    }

    public function test_find_by_name_and_creating_a_guest_in_the_pos(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake');
        $found = $this->getJson('/api/customers?q=Rita')->assertOk()->json('customers');
        $this->assertCount(1, $found);
        $r = $this->h_call($o, 'POST', '/customer', ['customer_id' => $found[0]['id'], 'entry' => 'lookup'])->assertOk();
        $this->assertSame('name', $r->json('order.adjustments.0.kind'));

        $new = $this->postJson('/api/customers', ['name' => 'Nia New', 'phone' => '0711'])->assertCreated()->json('customer.id');
        $this->assertDatabaseHas('customers', ['id' => $new, 'name' => 'Nia New']);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'customer_created']);
    }

    public function test_a_guest_cannot_be_checked_in_from_the_checkout_screen(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake');
        $this->h_call($o, 'POST', '/customer', ['card_number' => '1000000001', 'context' => 'checkout'])->assertStatus(422)
            ->assertJsonPath('code', 'BINDING_NOT_ALLOWED_AT_CHECKOUT');
    }

    // ------------------------------------------------------------ price categories and lists

    public function test_a_price_category_reprices_lines_and_removal_restores_them(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake');                                               // 6.00
        $r = $this->h_call($o, 'POST', '/customer', ['card_number' => '2000000002'])->assertOk();   // Sam: student prices
        $this->assertSame('5.40', $r->json('order.totals.total'));

        $r = $this->add($o, 'craft-ale')->assertOk();                               // priced from the category list: 3.60
        $this->assertSame('9.00', $r->json('order.totals.total'));

        $sam = Customer::where('card_number', '2000000002')->value('id');
        $r = $this->h_call($o, 'DELETE', "/customer/$sam")->assertOk();
        $this->assertSame('10.00', $r->json('order.totals.total'));                 // 6.00 + 4.00 again
    }

    public function test_a_price_category_can_be_picked_by_hand_and_replaced(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake');
        $cat = \App\Models\PriceCategory::where('code', 'student')->value('id');
        $this->assertSame('5.40', $this->h_call($o, 'POST', '/discounts/category', ['category_id' => $cat])->assertOk()->json('order.totals.total'));
        $this->h_call($o, 'POST', '/discounts/category', ['category_id' => $cat])->assertOk();
        $this->assertSame(1, Discount::where('order_id', $o)->where('type', 'price_category')->count());
        $row = Discount::where('order_id', $o)->first();
        $this->assertSame('6.00', $this->h_call($o, 'DELETE', '/discounts/'.$row->id)->assertOk()->json('order.totals.total'));
    }

    private function happyHour(): PriceList
    {
        $l = PriceList::create(['code' => 'happy', 'name' => 'Happy Hour', 'is_default' => false, 'priority' => 5, 'is_active' => true,
            'days' => [now()->addDay()->dayOfWeekIso]]);   // not scheduled today, so it is only reachable off schedule
        ItemPrice::create(['price_list_id' => $l->id, 'item_id' => $this->sku('lemon-cake'), 'size_id' => null, 'price' => 4]);

        return $l;
    }

    public function test_selling_off_schedule_needs_f_ips_reprices_unsent_lines_and_is_audited(): void
    {
        $l = $this->happyHour();
        $o = $this->tab('Kerry');
        $this->add($o, 'lemon-cake');
        $this->assertTrue($this->signIn('Kerry')->getJson("/api/orders/$o")->json('order.pricing.visible'));
        $this->assertFalse($this->signIn('James')->getJson("/api/orders/$o")->json('order.pricing.visible') ?? false);

        $this->signIn('Kerry');
        $r = $this->h_call($o, 'POST', '/price-list', ['price_list_id' => $l->id])->assertOk();
        $this->assertSame('4.00', $r->json('order.totals.total'));
        $this->assertSame('4.00', $this->add($o, 'lemon-cake')->json('order.items.1.unit_price'));    // new lines follow the forced list too
        $this->assertDatabaseHas('audit_log', ['event_type' => 'price_list_changed_off_schedule', 'order_id' => $o]);

        // Back to the schedule: both lines return to 6.00, including the one added while the list was forced.
        $this->assertSame('12.00', $this->h_call($o, 'POST', '/price-list', ['price_list_id' => null])->assertOk()->json('order.totals.total'));

        $j = $this->tab('James');
        $this->h_call($j, 'POST', '/price-list', ['price_list_id' => $l->id])->assertStatus(403);
    }

    public function test_one_line_can_use_another_price_list_and_go_back(): void
    {
        $l = $this->happyHour();
        $o = $this->tab('Kerry');
        $this->add($o, 'lemon-cake');
        $this->add($o, 'lemon-cake');
        $first = $this->line($o, 'Lemon Cake', 0);
        $this->h_call($o, 'POST', "/items/$first/price-list", ['price_list_id' => $l->id])->assertOk();
        $this->assertSame('10.00', $this->total($o));                               // 4.00 + 6.00
        $this->h_call($o, 'POST', "/items/$first/price-list", ['price_list_id' => null])->assertOk();
        $this->assertSame('12.00', $this->total($o));

        $this->add($o, 'craft-ale')->assertOk();
        $this->h_call($o, 'POST', '/items/'.$this->line($o, 'Craft Ale').'/price-list', ['price_list_id' => $l->id])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_PRICED_ON_LIST');
    }

    public function test_the_price_list_controls_hide_when_nothing_changed_for_a_day(): void
    {
        $l = $this->happyHour();
        PriceList::where('id', $l->id)->update(['updated_at' => now()->subDays(3)]);
        $o = $this->tab('Kerry');
        $this->assertFalse($this->signIn('Kerry')->getJson("/api/orders/$o")->json('order.pricing.visible'));
        $this->add($o, 'lemon-cake');
        $this->h_call($o, 'POST', '/price-list', ['price_list_id' => $l->id])->assertOk();   // the API still works...
        $this->assertTrue($this->signIn('Kerry')->getJson("/api/orders/$o")->json('order.pricing.visible'));   // ...and the controls show while in use
    }

    // ------------------------------------------------------------ interplay with earlier phases

    public function test_discounts_are_blocked_once_a_guest_bill_is_printed(): void
    {
        $o = $this->tab();
        $this->add($o, 'lemon-cake');
        $this->h_call($o, 'POST', '/guest-bill', ['guests' => [1]])->assertOk();
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('birthday')])->assertStatus(409)->assertJsonPath('code', 'DISCOUNTS_BLOCKED');
        $this->h_call($o, 'POST', '/customer', ['card_number' => '1000000001'])->assertStatus(409)->assertJsonPath('code', 'DISCOUNTS_BLOCKED');
        $this->h_call($o, 'POST', '/guest-bill/void', ['reason' => 'discount forgotten'])->assertOk();
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('birthday')])->assertOk();
    }

    public function test_guest_bills_share_discounts_and_rounding_to_the_cent(): void
    {
        config(['pos.discounts.rounding_in_guests_favour' => true]);
        $o = $this->tab('Kerry', 2);
        $this->add($o, 'blackberry-wine', ['guest' => 1]);                          // 5.75
        $this->add($o, 'lemon-cake', ['guest' => 2]);                               // 6.00
        $this->h_call($o, 'POST', '/discounts', ['preset_id' => $this->preset('birthday')])->assertOk();
        $whole = (float) $this->total($o);

        $a = $this->h_call($o, 'POST', '/guest-bill', ['guests' => [1]])->assertOk()->json('bill.total');
        $b = $this->h_call($o, 'POST', '/guest-bill', ['guests' => [2]])->assertOk()->json('bill.total');
        $this->assertEqualsWithDelta($whole, (float) $a + (float) $b, 0.0001);
    }

    public function test_merging_clears_discounts_guests_and_category_prices(): void
    {
        $src = $this->tab();
        $this->add($src, 'lemon-cake');
        $this->h_call($src, 'POST', '/customer', ['card_number' => '2000000002'])->assertOk();   // 5.40 on the student list
        $dest = $this->tab();
        $this->h_call($dest, 'POST', '/adjustments', ['discount_pct' => 5, 'surcharge_pct' => 0])->assertOk();

        $this->h_call($src, 'POST', '/merge', ['dest_order_id' => $dest])->assertOk();
        $this->assertSame(0, Discount::whereIn('order_id', [$src, $dest])->count());
        $this->assertSame(0, \DB::table('order_customers')->whereIn('order_id', [$src, $dest])->count());
        $this->assertSame(6.0, (float) OrderItem::where('order_id', $dest)->where('is_modifier', false)->value('unit_price'));
    }

    public function test_moving_items_to_another_order_takes_line_discounts_along(): void
    {
        $a = $this->tab();
        $this->add($a, 'lemon-cake');
        $this->add($a, 'craft-ale');
        $cake = $this->line($a, 'Lemon Cake');
        $this->h_call($a, 'POST', '/discounts', ['preset_id' => $this->preset('discretion'), 'value' => 50, 'line_ids' => [$cake]])->assertOk();

        $r = $this->h_call($a, 'POST', '/transfer/items', ['line_ids' => [$cake]])->assertOk();
        $new = (int) $r->json('target_order_id');
        $this->assertGreaterThan(0, $new);
        $this->assertSame($new, (int) Discount::whereNotNull('order_item_id')->value('order_id'));
        $this->assertSame('3.00', $this->total($new));
        $this->assertSame('4.00', $this->total($a));
    }
}
