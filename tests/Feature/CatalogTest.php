<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Catalog\PriceList;
use App\Services\Catalog\PriceResolver;
use Carbon\Carbon;

class CatalogTest extends PosApiTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function catalogFile(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cat').'.json';
        file_put_contents($path, json_encode($data));

        return $path;
    }

    private function seedData(): array
    {
        return json_decode(file_get_contents(database_path('catalog/menu.json')), true);
    }

    public function test_catalog_endpoints_require_authentication(): void
    {
        foreach (['catalog/menu', 'catalog/categories', 'catalog/quick-menus', 'catalog/items/1', 'out-of-stock'] as $url) {
            $this->getJson("/api/$url")->assertStatus(401);
        }
    }

    public function test_menu_matches_what_the_order_screen_used_to_hard_code(): void
    {
        $r = $this->signIn('James')->getJson('/api/catalog/menu')->assertOk();

        $tree = $r->json('tree');
        $this->assertSame(['item', 'Delivery Fee', '3.50'], [$tree[0]['type'], $tree[0]['name'], $tree[0]['price']]);
        $this->assertSame(
            ['Desserts', 'Wood-Fired', 'Drinks', 'Services', 'Gift Cards', 'Buffet', "Chef's Picks"],
            collect($tree)->where('type', 'category')->pluck('name')->values()->all()
        );

        $quick = collect($r->json('quick_menus'));
        $this->assertSame(["Chef's Picks", 'Wood-Fired', 'Sweets'], $quick->pluck('name')->all());
        $this->assertCount(15, $quick->first()['items']);
        $this->assertSame('Margherita Pizza', $quick->first()['items'][0]['name']);
    }

    public function test_item_detail_has_sizes_nutrition_and_modifier_groups(): void
    {
        $coffee = Item::where('sku', 'barley-coffee')->firstOrFail();
        $c = $this->signIn('James')->getJson("/api/catalog/items/{$coffee->id}")->assertOk()->json('item');

        $this->assertSame(['Small', 'Medium', 'Large'], array_column($c['sizes'], 'name'));
        $this->assertSame('Medium', collect($c['sizes'])->firstWhere('default', true)['name']);
        $this->assertSame('4.00', $c['price']);
        $this->assertSame(['Milk'], $c['allergens']);
        $this->assertSame([96.16, 295.2], $c['nutrition']['calories']);

        $pizza = Item::where('sku', 'margherita-pizza')->firstOrFail();
        $p = $this->getJson("/api/catalog/items/{$pizza->id}")->json('item');
        $this->assertSame(['Preparation', 'Toppings', 'Crust', 'Requests'], array_column($p['modifier_groups'], 'title'));
        $this->assertSame('0.50', collect($p['modifier_groups'][1]['options'])->firstWhere('name', 'Cheddar')['price']);
    }

    public function test_unknown_item_is_404(): void
    {
        $this->signIn('James')->getJson('/api/catalog/items/999999')->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_import_is_idempotent(): void
    {
        $this->artisan('catalog:import')->assertExitCode(0);   // the first run settles the seeded rows with the file
        $before = [Item::count(), \App\Models\Catalog\Category::count(), \App\Models\Catalog\ItemPrice::count()];
        $this->artisan('catalog:import')->assertExitCode(0);

        $this->assertSame($before, [Item::count(), \App\Models\Catalog\Category::count(), \App\Models\Catalog\ItemPrice::count()]);
        $this->assertSame(34, Item::count());
    }

    public function test_invalid_file_is_rejected_and_changes_nothing(): void
    {
        $data = $this->seedData();
        $data['items'][0]['prices'] = []; // no default-list price
        $data['quick_menus'][0]['items'][] = 'no-such-sku';
        $path = $this->catalogFile($data);

        $this->artisan('catalog:import', ['file' => $path])->assertExitCode(1);
        $this->artisan('catalog:import', ['file' => $path, '--check' => true])->assertExitCode(1);

        $this->assertSame(34, Item::count());
        $this->assertSame('11.00', $this->signIn('James')->getJson('/api/catalog/menu')->json('quick_menus.0.items.0.price'));
    }

    public function test_import_updates_prices_in_place_and_prune_deactivates_missing_items(): void
    {
        $data = $this->seedData();
        $data['items'] = array_values(array_filter($data['items'], fn ($i) => in_array($i['sku'], ['margherita-pizza', 'craft-ale', 'delivery-fee'], true)));
        $data['items'][0]['prices']['standard']['45 cm'] = 12.5;   // the pizza is priced per size; 45 cm is the default
        $data['tree'] = [['item' => 'delivery-fee'], ['code' => 'bar', 'name' => 'Bar', 'items' => ['craft-ale']]];
        $data['quick_menus'] = [['code' => 'chefs-picks', 'name' => "Chef's Picks", 'items' => ['margherita-pizza']]];
        $path = $this->catalogFile($data);

        $code = \Illuminate\Support\Facades\Artisan::call('catalog:import', ['file' => $path, '--prune' => true]);
        $this->assertSame(0, $code, \Illuminate\Support\Facades\Artisan::output());

        $menu = $this->signIn('James')->getJson('/api/catalog/menu')->json();
        $this->assertSame('12.50', $menu['quick_menus'][0]['items'][0]['price']);
        $this->assertSame(['Bar'], collect($menu['tree'])->where('type', 'category')->pluck('name')->all());
        $this->assertSame(3, Item::where('is_active', true)->count());
        $this->assertSame(3, Item::count() - Item::where('is_active', false)->count());
    }

    public function test_scheduled_price_list_wins_only_inside_its_window(): void
    {
        $happy = PriceList::create([
            'code' => 'happy', 'name' => 'Happy hour', 'priority' => 10, 'days' => [1, 2, 3, 4, 5, 6, 7],
            'starts_at' => '16:00:00', 'ends_at' => '18:00:00',
        ]);
        $ale = Item::where('sku', 'craft-ale')->firstOrFail();
        $ale->prices()->create(['price_list_id' => $happy->id, 'price' => 3.00]);

        $resolver = new PriceResolver;
        $inside = $resolver->resolve($ale->load('prices'), null, Carbon::parse('2026-10-07 17:00'));
        $outside = (new PriceResolver)->resolve($ale, null, Carbon::parse('2026-10-07 12:00'));

        $this->assertSame(['3.00', $happy->id], [$inside['price'], $inside['price_list_id']]);
        $this->assertSame(['4.00', 'standard'], [$outside['price'], $outside['price_list']]);

        // The API uses the current time and names the list it used.
        Carbon::setTestNow('2026-10-07 17:00:00');
        $row = collect($this->signIn('James')->getJson('/api/catalog/menu')->json('quick_menus.0.items'))->firstWhere('sku', 'craft-ale');
        $this->assertSame(['3.00', $happy->id], [$row['price'], $row['price_list_id']]);

        // An item the scheduled list doesn't price falls back to the default list.
        $pizza = collect($this->getJson('/api/catalog/menu')->json('quick_menus.0.items'))->firstWhere('sku', 'margherita-pizza');
        $this->assertSame('11.00', $pizza['price']);
    }

    public function test_schedule_rules_for_days_and_overnight_windows(): void
    {
        $weekend = new PriceList(['days' => [6, 7], 'starts_at' => null, 'ends_at' => null]);
        $this->assertTrue(PriceResolver::isScheduledAt($weekend, Carbon::parse('2026-10-10 12:00'))); // Saturday
        $this->assertFalse(PriceResolver::isScheduledAt($weekend, Carbon::parse('2026-10-07 12:00'))); // Wednesday

        $late = new PriceList(['days' => [5], 'starts_at' => '22:00:00', 'ends_at' => '02:00:00']); // Friday night
        $this->assertTrue(PriceResolver::isScheduledAt($late, Carbon::parse('2026-10-09 23:00'))); // Fri 23:00
        $this->assertTrue(PriceResolver::isScheduledAt($late, Carbon::parse('2026-10-10 01:00'))); // Sat 01:00 still Friday's window
        $this->assertFalse(PriceResolver::isScheduledAt($late, Carbon::parse('2026-10-10 03:00')));
        $this->assertFalse(PriceResolver::isScheduledAt($late, Carbon::parse('2026-10-09 12:00')));
    }

    public function test_order_screen_and_oos_page_no_longer_hard_code_the_menu(): void
    {
        $order = file_get_contents(public_path('assets/js/order-screen.js'));
        $oos = file_get_contents(public_path('assets/js/out-of-stock.js'));

        foreach (['Herb Roasted Ribs', 'Smoked Brisket', 'Blackberry Wine', "€25 Gift Card"] as $name) {
            $this->assertStringNotContainsString($name, $order);
        }
        $this->assertStringContainsString('api/catalog/menu', $order);
        $this->assertStringNotContainsString('Big Daddy', $oos);
        $this->assertStringContainsString('api/out-of-stock', $oos);
    }
}
