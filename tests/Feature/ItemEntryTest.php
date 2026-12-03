<?php

namespace Tests\Feature;

use App\Models\Catalog\Ingredient;
use App\Models\Catalog\Item;
use App\Models\Catalog\ModifierOption;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\StockMovement;

/** Phase 5: modifiers, sizes, build-your-own, weighed items, mixes, courses and stock write-off. */
class ItemEntryTest extends PosApiTestCase
{
    private int $orderId;

    private int $rev;

    private function open(string $as = 'Kerry', string $type = 'tab'): void
    {
        $r = $this->signIn($as);
        if ($type === 'table') {
            $table = \App\Models\RestaurantTable::first();
            $res = $r->postJson('/api/orders/open', ['table_id' => $table->id, 'guest_count' => 2])->assertOk();
        } else {
            $res = $r->postJson('/api/tabs/create', ['tab_name' => 'p5'])->assertOk();
        }
        $this->orderId = $res->json('order_id');
        $this->rev = Order::findOrFail($this->orderId)->revision;
    }

    private function send(string $method, string $path, array $body = [])
    {
        $r = $this->json($method, "/api/orders/{$this->orderId}$path", $body + ['revision' => $this->rev]);
        if ($r->status() === 200 && $r->json('order.revision')) {
            $this->rev = $r->json('order.revision');
        }

        return $r;
    }

    private function h_id(string $sku): int
    {
        return Item::where('sku', $sku)->firstOrFail()->id;
    }

    private function opt(string $name, ?string $group = null): int
    {
        $q = ModifierOption::where('name', $name);
        $group && $q->whereHas('group', fn ($g) => $g->where('code', $group));

        return $q->firstOrFail()->id;
    }

    private function add(string $sku, array $extra = [])
    {
        return $this->send('POST', '/items', ['item_id' => $this->h_id($sku)] + $extra);
    }

    private function stock(string $code): float
    {
        return round((float) StockMovement::whereIn('ingredient_id', Ingredient::where('code', $code)->pluck('id'))->sum('qty'), 4);
    }

    // ------------------------------------------------------------ burger write-off

    public function test_default_burger_has_no_modifier_rows_and_writes_off_its_recipe(): void
    {
        $this->open();
        $this->add('classic-burger')->assertOk();
        $this->assertSame(0, OrderItem::where('is_modifier', true)->count());
        $this->send('POST', '/fire')->assertOk();

        $this->assertSame(-1.0, $this->stock('bun'));
        $this->assertSame(-0.15, $this->stock('beef'));
        $this->assertSame(-0.02, $this->stock('onion'));
    }

    public function test_burger_with_most_ingredients_removed_writes_off_only_what_was_served(): void
    {
        $this->open();
        $mods = [
            ['option_id' => $this->opt('Beef patty'), 'qty' => 0],
            ['option_id' => $this->opt('Onion'), 'qty' => 0],
            ['option_id' => $this->opt('Mustard'), 'qty' => 0],
            ['option_id' => $this->opt('Fish'), 'qty' => 1],
        ];
        $r = $this->add('classic-burger', ['modifiers' => $mods])->assertOk();
        $labels = collect($r->json('order.items.0.modifiers'))->pluck('label')->all();
        $this->assertContains('No Beef patty', $labels);
        $this->assertContains('Fish', $labels);

        $this->send('POST', '/fire')->assertOk();
        $this->assertSame(0.0, $this->stock('beef'));
        $this->assertSame(0.0, $this->stock('onion'));
        $this->assertSame(0.0, $this->stock('mustard'));
        $this->assertSame(-0.12, $this->stock('fish'));
        $this->assertSame(-0.01, $this->stock('ketchup'));   // untouched default
        $this->assertSame(-1.0, $this->stock('bun'));
    }

    public function test_extra_units_are_charged_but_defaults_are_not(): void
    {
        $this->open();
        $r = $this->add('classic-burger', ['qty' => 2, 'modifiers' => [
            ['option_id' => $this->opt('Beef patty'), 'qty' => 2],   // one extra at 2.50
            ['option_id' => $this->opt('Onion'), 'qty' => 1],        // default, no charge
            ['option_id' => $this->opt('Mayonnaise'), 'qty' => 2],   // two at 0.50
        ]])->assertOk();
        // (12 + 2.50 + 1.00) x 2
        $this->assertSame('31.00', $r->json('order.items.0.line_total'));
        $this->assertSame('Extra Beef patty', $r->json('order.items.0.modifiers.0.label'));
    }

    public function test_modifier_quantity_limit_and_unknown_option(): void
    {
        $this->open();
        $this->add('classic-burger', ['modifiers' => [['option_id' => $this->opt('Beef patty'), 'qty' => 3]]])
            ->assertStatus(422)->assertJsonPath('code', 'MODIFIER_QTY_MAX');
        $this->add('classic-burger', ['modifiers' => [['option_id' => 999999, 'qty' => 1]]])
            ->assertStatus(422)->assertJsonPath('code', 'BAD_MODIFIER');
    }

    public function test_optional_for_all_group_is_offered_on_prepared_items_only(): void
    {
        $this->signIn('Kerry');
        $burger = $this->getJson('/api/catalog/items/'.$this->h_id('classic-burger'))->json('item');
        $this->assertContains('Requests', array_column($burger['modifier_groups'], 'title'));
        $card = $this->getJson('/api/catalog/items/'.$this->h_id('gift-card-10'))->json('item');
        $this->assertSame([], $card['modifier_groups']);
    }

    public function test_relative_label_setting_off_shows_counts(): void
    {
        config(['pos.show_relative_modifier_qty' => false]);
        $this->open();
        $r = $this->add('classic-burger', ['modifiers' => [['option_id' => $this->opt('Beef patty'), 'qty' => 2]]])->assertOk();
        $this->assertSame('2× Beef patty', $r->json('order.items.0.modifiers.0.label'));
    }

    // ------------------------------------------------------------ sizes and build-your-own

    public function test_size_change_reprices_and_blocked_option_is_refused(): void
    {
        $this->open();
        $r = $this->add('margherita-pizza')->assertOk();
        $this->assertSame('11.00', $r->json('order.items.0.unit_price'));
        $line = $r->json('order.items.0.id');

        $small = \App\Models\Catalog\Size::where('name', '30 cm')->firstOrFail()->id;
        $r = $this->send('PATCH', "/items/$line", ['size_id' => $small])->assertOk();
        $this->assertSame(['30 cm', '9.00'], [$r->json('order.items.0.size'), $r->json('order.items.0.unit_price')]);

        $this->add('margherita-pizza', ['size_id' => $small, 'modifiers' => [['option_id' => $this->opt('Thin crust'), 'qty' => 1]]])
            ->assertStatus(422)->assertJsonPath('code', 'BLOCKED_AT_SIZE');

        // Thin crust at the default size, then shrinking the size is refused.
        $r = $this->add('margherita-pizza', ['modifiers' => [['option_id' => $this->opt('Thin crust'), 'qty' => 1]]])->assertOk();
        $this->send('PATCH', '/items/'.$r->json('order.items.1.id'), ['size_id' => $small])
            ->assertStatus(422)->assertJsonPath('code', 'BLOCKED_AT_SIZE');
    }

    public function test_split_pizza_prices_average_and_cannot_be_split_among_guests(): void
    {
        $this->open();
        $r = $this->add('margherita-pizza', ['split_item_id' => $this->h_id('pepperoni-pizza')])->assertOk();
        $line = $r->json('order.items.0');
        $this->assertSame('11.50', $line['unit_price']);   // (11 + 12) / 2
        $this->assertTrue($line['is_split']);
        $this->assertFalse($line['can_split_among_guests']);
        $this->assertStringContainsString('Pepperoni', $line['name']);

        $this->add('margherita-pizza', ['split_item_id' => $this->h_id('classic-burger')])
            ->assertStatus(422)->assertJsonPath('code', 'SPLIT_NOT_ALLOWED');
    }

    public function test_half_toppings_cost_half_and_swap_and_reset_work(): void
    {
        $this->open();
        $r = $this->add('margherita-pizza', ['modifiers' => [['option_id' => $this->opt('Cheddar'), 'qty' => 1, 'half' => 1]]])->assertOk();
        $this->assertSame('11.25', $r->json('order.items.0.line_total'));   // 11 + 0.50 / 2
        $line = $r->json('order.items.0.id');

        $r = $this->send('PATCH', "/items/$line", ['item_id' => $this->h_id('bbq-pizza')])->assertOk();
        $this->assertSame('BBQ Pizza', $r->json('order.items.0.name'));
        $this->assertSame(1, count($r->json('order.items.0.modifiers')));

        $r = $this->send('PATCH', "/items/$line", ['reset' => true])->assertOk();
        $this->assertSame([], $r->json('order.items.0.modifiers'));

        // Halves only exist on build-your-own items.
        $this->add('classic-burger', ['modifiers' => [['option_id' => $this->opt('Fish'), 'qty' => 1, 'half' => 1]]])
            ->assertStatus(422)->assertJsonPath('code', 'HALVES_NOT_ALLOWED');
    }

    // ------------------------------------------------------------ weighed items

    private function weigh(array $over = []): array
    {
        return ['weight' => $over + ['gross_kg' => 0.75, 'source' => 'barcode', 'containers' => [['ingredient' => 'plate', 'count' => 1]]]];
    }

    public function test_weighed_item_uses_net_weight_and_writes_off_containers_exactly(): void
    {
        $this->open();
        $r = $this->add('salad-by-weight', $this->weigh())->assertOk();
        $l = $r->json('order.items.0');
        $this->assertSame(0.5, $l['qty']);                  // 0.75 - 0.25 plate
        $this->assertSame('9.00', $l['line_total']);        // 0.5 kg x 18
        $this->assertSame([['name' => 'Plate', 'count' => 1]], $l['containers']);

        $this->send('POST', '/fire')->assertOk();
        $this->assertSame(-0.5, $this->stock('salad'));
        $this->assertSame(-1.0, $this->stock('plate'));
    }

    public function test_weighed_item_errors(): void
    {
        $this->open();
        $this->add('salad-by-weight')->assertStatus(422)->assertJsonPath('code', 'WEIGHT_REQUIRED');
        $this->add('classic-burger', $this->weigh())->assertStatus(422)->assertJsonPath('code', 'NOT_WEIGHED');
        $this->add('salad-by-weight', $this->weigh(['gross_kg' => 0.2]))->assertStatus(422)->assertJsonPath('code', 'WEIGHT_TOO_LOW');
        $this->add('salad-by-weight', $this->weigh(['scale_status' => 'hardware_failure']))->assertStatus(503)->assertJsonPath('code', 'SCALE_HARDWARE_FAILURE');
        $this->add('salad-by-weight', $this->weigh(['scale_status' => 'connection_failure']))->assertStatus(503)->assertJsonPath('code', 'SCALE_CONNECTION_FAILURE');
        $this->add('salad-by-weight', $this->weigh(['scale_status' => 'unstable']))->assertStatus(422)->assertJsonPath('code', 'SCALE_UNSTABLE');
        $this->assertSame(0, OrderItem::count());
    }

    public function test_manual_weight_needs_F_EFA_but_scale_and_barcode_do_not(): void
    {
        $this->open('James');
        $this->add('salad-by-weight', $this->weigh(['source' => 'manual']))->assertStatus(403);
        $this->add('salad-by-weight', $this->weigh(['source' => 'barcode']))->assertOk();
        $this->staff('James')->permissions()->attach('F_EFA');
        $this->add('salad-by-weight', $this->weigh(['source' => 'manual']))->assertOk();
    }

    public function test_a_preset_portion_sells_an_exact_weight_without_a_scale_or_key_in_right(): void
    {
        $this->open('James');
        \App\Models\Catalog\Item::where('sku', 'salad-by-weight')->update(['weight_portions' => json_encode([100, 300, 500])]);
        $l = $this->add('salad-by-weight', ['weight' => ['gross_kg' => 0.3, 'source' => 'portion']])->assertOk()->json('order.items.0');
        $this->assertSame(0.3, $l['qty']);
        $this->assertSame('5.40', $l['line_total']);                         // 0.3 kg x 18
        $this->add('salad-by-weight', ['weight' => ['gross_kg' => 0.5, 'source' => 'portion']])->assertOk();
        $this->add('salad-by-weight', ['weight' => ['gross_kg' => 0.25, 'source' => 'portion']])->assertStatus(422)->assertJsonPath('code', 'BAD_PORTION');
        $this->add('steak-by-weight', ['weight' => ['gross_kg' => 0.3, 'source' => 'portion']])->assertStatus(422)->assertJsonPath('code', 'BAD_PORTION');   // no portions set on it
        $menu = collect($this->signIn('James')->getJson('/api/catalog')->json('items') ?? [])->firstWhere('sku', 'salad-by-weight');
        if ($menu) {
            $this->assertSame([100, 300, 500], $menu['portions_g']);
        }
    }

    public function test_fractional_quantity_policy_matrix(): void
    {
        $this->open('James');
        $this->staff('James')->permissions()->attach('F_EFA');

        config(['pos.fractional_quantity' => 'in_use']);
        $this->add('lemon-cake', ['qty' => 0.5])->assertOk();

        config(['pos.fractional_quantity' => 'not_in_use']);
        $this->add('lemon-cake', ['qty' => 0.5])->assertStatus(422)->assertJsonPath('code', 'FRACTIONS_DISABLED');

        config(['pos.fractional_quantity' => 'weighed_only']);
        $this->add('lemon-cake', ['qty' => 0.5])->assertStatus(422)->assertJsonPath('code', 'FRACTIONS_DISABLED');
        $this->add('salad-by-weight', $this->weigh(['source' => 'barcode']))->assertOk();   // weighed items always work
        $this->add('lemon-cake', ['qty' => 2])->assertOk();
    }

    public function test_post_cook_adjustment_changes_weight_only_and_is_audited(): void
    {
        $this->open();
        $r = $this->add('steak-by-weight', ['weight' => ['gross_kg' => 0.65, 'source' => 'barcode', 'containers' => [['ingredient' => 'plate', 'count' => 1]]]])->assertOk();
        $line = $r->json('order.items.0.id');
        $this->send('POST', '/fire')->assertOk();

        $this->send('POST', "/items/$line/weight", ['net_kg' => 0.3, 'reason' => 'lost water'] + ['modifiers' => []])
            ->assertStatus(422)->assertJsonPath('code', 'MODIFIERS_LOCKED');
        $this->send('POST', "/items/$line/weight", ['net_kg' => 0.3])->assertStatus(422);   // reason missing
        $r = $this->send('POST', "/items/$line/weight", ['net_kg' => 0.3, 'reason' => 'lost water'])->assertOk();
        $this->assertSame(0.3, $r->json('order.items.0.qty'));
        $this->assertSame('7.20', $r->json('order.items.0.line_total'));
        $this->assertSame(-0.3, $this->stock('beef'));      // -0.4 at fire, +0.1 correction
        $this->assertDatabaseHas('audit_log', ['event_type' => 'weight_adjusted_post_cook', 'order_id' => $this->orderId]);

        // An item without the flag can't be adjusted.
        $r = $this->add('salad-by-weight', $this->weigh())->assertOk();
        $this->send('POST', '/fire')->assertOk();
        $this->send('POST', '/items/'.$r->json('order.items.1.id').'/weight', ['net_kg' => 0.1, 'reason' => 'nope'])
            ->assertStatus(422)->assertJsonPath('code', 'WEIGHT_ADJUST_NOT_ALLOWED');
    }

    // ------------------------------------------------------------ mixes

    public function test_mix_links_drinks_with_ratios_that_sum_to_one(): void
    {
        $this->open();
        $a = $this->add('craft-ale')->assertOk()->json('order.items.0.id');
        $b = $this->add('berry-wine')->assertOk()->json('order.items.1.id');

        $r = $this->send('POST', '/mix', ['line_ids' => [$a, $b]])->assertOk();
        $g = $r->json('order.items.0.mix.group');
        $this->assertSame([0.5, 0.5], [$r->json('order.items.0.mix.ratio'), $r->json('order.items.1.mix.ratio')]);
        $this->assertSame($g, $r->json('order.items.1.mix.group'));

        $this->send('POST', "/mix/$g/ratios", ['ratios' => [$a => 0.7, $b => 0.4]])->assertStatus(422)->assertJsonPath('code', 'MIX_RATIOS_INVALID');
        $r = $this->send('POST', "/mix/$g/ratios", ['ratios' => [$a => 0.7, $b => 0.3]])->assertOk();
        $this->assertSame(0.7, $r->json('order.items.0.mix.ratio'));

        // Deleting one member dissolves a two-drink mix.
        $r = $this->send('DELETE', "/items/$b")->assertOk();
        $this->assertNull($r->json('order.items.0.mix'));
        // Rows stay separate and priced individually.
        $this->assertSame('4.00', $r->json('order.items.0.line_total'));
    }

    public function test_mix_rules(): void
    {
        $this->open();
        $a = $this->add('craft-ale')->assertOk()->json('order.items.0.id');
        $this->send('POST', '/mix', ['line_ids' => [$a]])->assertStatus(422);
        $b = $this->add('berry-wine')->assertOk()->json('order.items.1.id');
        $this->send('POST', '/mix', ['line_ids' => [$a, $b]])->assertOk();
        $this->send('POST', '/mix', ['line_ids' => [$a, $b]])->assertStatus(422)->assertJsonPath('code', 'MIX_NOT_ALLOWED');
        $g = OrderItem::find($a)->mix_group_id;
        $this->send('DELETE', "/mix/$g")->assertOk();
        $this->assertNull(OrderItem::find($a)->mix_group_id);
    }

    // ------------------------------------------------------------ courses

    public function test_courses_gating_clamp_and_fire_next(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open('Kerry', 'table');
        $r = $this->add('lemon-cake', ['course_no' => 3])->assertOk();
        $this->assertSame(3, $r->json('order.items.0.course_no'));
        $this->assertSame('Dessert', $r->json('order.items.0.course_name'));
        $this->assertNotNull($r->json('order.courses'));

        $r = $this->add('craft-ale', ['course_no' => 9])->assertOk();   // beyond max 4 folds into the first course
        $this->assertSame(1, $r->json('order.items.1.course_no'));
        $this->assertNotEmpty($r->json('notices'));

        // Send releases VIP and course 1 only; the dessert waits.
        $r = $this->send('POST', '/fire')->assertOk();
        $this->assertSame(['queued', 'new'], [$r->json('order.items.1.state'), $r->json('order.items.0.state')]);
        $this->send('POST', '/fire')->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_SEND');

        $this->send('POST', '/fire-next-course')->assertOk();
        $this->assertSame('queued', OrderItem::where('name', 'Lemon Cake')->value('status'));
        $this->send('POST', '/fire-next-course')->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_SEND');
        $this->assertSame(2, PrintJob::where('order_id', $this->orderId)->count());
    }

    public function test_courses_are_not_available_on_tabs_and_quick_receipts(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open('Kerry', 'tab');
        $r = $this->add('lemon-cake')->assertOk();
        $this->assertNull($r->json('order.courses'));
        $this->assertNull($r->json('order.items.0.course_no'));
        $this->add('lemon-cake', ['course_no' => 3])->assertStatus(422)->assertJsonPath('code', 'COURSES_NOT_AVAILABLE');
        $this->send('POST', '/fire-next-course')->assertStatus(422)->assertJsonPath('code', 'COURSES_NOT_AVAILABLE');

        $q = $this->postJson('/api/orders/quick')->assertOk();
        $this->orderId = $q->json('order_id');
        $this->rev = Order::find($this->orderId)->revision;
        $this->add('lemon-cake', ['course_no' => 2])->assertStatus(422)->assertJsonPath('code', 'COURSES_NOT_AVAILABLE');
    }

    public function test_course_can_be_reassigned_on_an_unsent_line(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open('Kerry', 'table');
        $line = $this->add('lemon-cake')->json('order.items.0.id');
        $r = $this->send('PATCH', "/items/$line", ['course_no' => 2])->assertOk();
        $this->assertSame('Main', $r->json('order.items.0.course_name'));
    }

    // ------------------------------------------------------------ stock reversal

    public function test_deleting_a_queued_line_returns_stock_but_a_cooking_one_does_not(): void
    {
        $this->open();
        $a = $this->add('classic-burger')->json('order.items.0.id');
        $this->send('POST', '/fire')->assertOk();
        $this->assertSame(-1.0, $this->stock('bun'));
        $this->send('DELETE', "/items/$a", ['reason' => 'guest left'])->assertOk();
        $this->assertSame(0.0, $this->stock('bun'));

        $b = $this->add('classic-burger')->json('order.items.0.id');
        $this->send('POST', '/fire')->assertOk();
        OrderItem::whereKey($b)->update(['status' => 'cooking']);
        $this->send('DELETE', "/items/$b", ['reason' => 'dropped it'])->assertOk();
        $this->assertSame(-1.0, $this->stock('bun'));   // food was cooked: stays written off
    }

    public function test_counted_balance_runs_down_when_sent(): void
    {
        $this->open();
        \App\Models\Catalog\OutOfStock::create(['item_id' => $this->h_id('lemon-cake'), 'balance' => 3]);
        $this->add('lemon-cake', ['qty' => 2])->assertOk();
        $this->send('POST', '/fire')->assertOk();
        $this->assertSame('1.000', (string) \App\Models\Catalog\OutOfStock::where('item_id', $this->h_id('lemon-cake'))->value('balance'));
    }
}
