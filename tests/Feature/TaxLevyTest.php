<?php

namespace Tests\Feature;

use App\Models\Catalog\Category;
use App\Models\Catalog\CategoryItem;
use App\Models\Catalog\Item;
use App\Models\GuestBill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Orders\TotalsService;

/** Taxes and levies worked out line by line, with exemptions by item or category, on totals and on guest bills. */
class TaxLevyTest extends PosApiTestCase
{
    private function charges(bool $compound = false, bool $inclusive = false): void
    {
        config(['pos.taxes' => [
            ['code' => 'LV', 'name' => 'Tourism levy', 'rate' => 2.0, 'inclusive' => $inclusive, 'kind' => 'levy', 'compound' => false],
            ['code' => 'VT', 'name' => 'VAT', 'rate' => 16.0, 'inclusive' => $inclusive, 'kind' => 'tax', 'compound' => $compound],
        ]]);
    }

    /** Two lines: a pizza (1 x 100.00) and a cake (1 x 50.00); returns [totals, pizza item, cake item]. */
    private function totals(): array
    {
        $pizza = Item::where('sku', 'margherita-pizza')->firstOrFail();
        $cake = Item::where('sku', 'lemon-cake')->firstOrFail();
        $items = collect([
            (new OrderItem(['item_id' => $pizza->id, 'name' => 'P', 'qty' => 1, 'unit_price' => '100.00', 'default_qty' => 0]))->forceFill(['id' => 1, 'is_modifier' => false, 'is_comment' => false]),
            (new OrderItem(['item_id' => $cake->id, 'name' => 'C', 'qty' => 1, 'unit_price' => '50.00', 'default_qty' => 0]))->forceFill(['id' => 2, 'is_modifier' => false, 'is_comment' => false]),
        ]);

        return [app(TotalsService::class)->compute($items), $pizza, $cake];
    }

    private function exemptCategory(Item $item, array $codes, ?Category $parent = null): Category
    {
        $cat = Category::create(['code' => 'cat-'.uniqid(), 'name' => 'Cat '.uniqid(), 'parent_id' => $parent?->id, 'exempt_taxes' => $codes]);
        CategoryItem::create(['category_id' => $cat->id, 'item_id' => $item->id, 'position' => 0]);

        return $cat;
    }

    public function test_without_exemptions_every_line_pays_every_tax_and_levy(): void
    {
        $this->charges();
        [$t] = $this->totals();
        $this->assertSame(['3.00', '24.00', '27.00'], [$t['taxes'][0]['amount'], $t['taxes'][1]['amount'], $t['tax']]);   // 2% and 16% of 150.00
        $this->assertSame(['LV', 'VT'], array_column($t['taxes'], 'code'));
        $this->assertSame('177.00', $t['total']);   // both are added on top
        $this->assertFalse($t['tax_inclusive']);
    }

    public function test_a_category_exempt_from_the_levy_leaves_it_off_those_items_only(): void
    {
        $this->charges();
        [, , $cake] = $this->totals();
        $this->exemptCategory($cake, ['lv']);   // codes are not case sensitive
        [$t] = $this->totals();
        $this->assertSame('2.00', $t['taxes'][0]['amount']);   // levy on the pizza only
        $this->assertSame('24.00', $t['taxes'][1]['amount']);  // VAT on both
        $this->assertSame('176.00', $t['total']);
        $this->assertSame(['LV'], $t['lines'][2]['tax_exempt']);
        $this->assertArrayNotHasKey('tax_exempt', $t['lines'][1]);
    }

    public function test_an_exemption_on_a_parent_category_covers_the_categories_below_it(): void
    {
        $this->charges();
        [, , $cake] = $this->totals();
        $parent = Category::create(['code' => 'parent', 'name' => 'Parent', 'exempt_taxes' => ['VT', 'LV']]);
        $this->exemptCategory($cake, [], $parent);
        [$t] = $this->totals();
        $this->assertSame(['2.00', '16.00', '18.00', '168.00'], [$t['taxes'][0]['amount'], $t['taxes'][1]['amount'], $t['tax'], $t['total']]);   // the pizza pays; the cake is exempt from both
        $this->assertSame(['LV', 'VT'], $t['lines'][2]['tax_exempt']);
    }

    public function test_an_item_can_be_exempt_on_its_own_or_ignore_its_category(): void
    {
        $this->charges();
        [, $pizza, $cake] = $this->totals();
        $this->exemptCategory($cake, ['VT', 'LV']);
        [$t] = $this->totals();
        $this->assertSame(['2.00', '16.00', '18.00', '168.00'], [$t['taxes'][0]['amount'], $t['taxes'][1]['amount'], $t['tax'], $t['total']]);   // the cake pays nothing

        $cake->update(['own_tax_only' => true, 'exempt_taxes' => ['LV']]);   // its own list wins: VAT is charged again
        [$t] = $this->totals();
        $this->assertSame(['2.00', '24.00'], [$t['taxes'][0]['amount'], $t['taxes'][1]['amount']]);

        $pizza->update(['exempt_taxes' => ['VT']]);   // and an item can be exempt by itself
        [$t] = $this->totals();
        $this->assertSame('8.00', $t['taxes'][1]['amount']);   // VAT on the cake only
    }

    public function test_discounts_reduce_what_is_taxed_and_a_compound_tax_is_worked_on_the_levy_too(): void
    {
        $this->charges(compound: true);
        [$t] = $this->totals();
        $this->assertSame('3.00', $t['taxes'][0]['amount']);
        $this->assertSame('24.48', $t['taxes'][1]['amount']);   // 16% of 150.00 + 3.00
        $this->assertSame('177.48', $t['total']);
    }

    public function test_inclusive_taxes_are_extracted_and_never_added(): void
    {
        $this->charges(inclusive: true);
        [$t] = $this->totals();
        $this->assertSame('150.00', $t['total']);
        $this->assertSame(['2.94', '20.69'], [$t['taxes'][0]['amount'], $t['taxes'][1]['amount']]);   // 150 x 2/102 and 150 x 16/116
        $this->assertTrue($t['tax_inclusive']);
    }

    public function test_guest_bills_carry_each_tax_by_what_that_guest_ordered_and_add_up_to_the_order(): void
    {
        $this->charges();
        [, , $cake] = $this->totals();
        $this->exemptCategory($cake, ['LV']);
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 2])->assertOk()->json('order_id');
        $body = fn (array $b) => $b + ['revision' => Order::findOrFail($o)->revision];
        $this->postJson("/api/orders/$o/items", $body(['item_id' => Item::where('sku', 'margherita-pizza')->value('id'), 'guest' => 1]))->assertOk();
        $this->postJson("/api/orders/$o/items", $body(['item_id' => $cake->id, 'guest' => 2]))->assertOk();
        $whole = $this->getJson("/api/orders/$o/totals")->json('totals');

        $this->postJson("/api/orders/$o/guest-bill", $body(['guests' => [1]]))->assertOk();
        $this->postJson("/api/orders/$o/guest-bill", $body(['guests' => [2]]))->assertOk();
        $bills = GuestBill::where('order_id', $o)->orderBy('id')->get();

        $this->assertSame(['LV', 'VT'], array_column($bills[0]->tax_lines, 'code'));
        $this->assertSame('0.00', collect($bills[1]->tax_lines)->firstWhere('code', 'LV')['amount']);   // guest 2 only had the cake: no levy
        foreach ($whole['taxes'] as $x) {
            $sum = $bills->sum(fn ($b) => (int) collect($b->tax_lines)->firstWhere('code', $x['code'])['amount_cents']);
            $this->assertSame($x['amount_cents'], $sum, $x['code']);
        }
        foreach (['subtotal', 'tax', 'total'] as $k) {
            $this->assertSame($whole[$k], number_format((float) $bills->sum($k), 2, '.', ''), $k);
        }
    }
}
