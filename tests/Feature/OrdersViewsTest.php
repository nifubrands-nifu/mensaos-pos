<?php

namespace Tests\Feature;

class OrdersViewsTest extends PosApiTestCase
{
    protected bool $demoOrders = true;

    public function test_floorplan_lists_sections_tables_and_live_status(): void
    {
        $res = $this->signIn('James')->getJson('/api/tables/floorplan')->assertOk();

        $sections = collect($res->json('sections'));
        $this->assertSame(['Bar', 'Terrace', 'Main Restaurant'], $sections->pluck('name')->all());
        $this->assertCount(30, $sections->pluck('tables')->flatten(1));

        $tables = $sections->pluck('tables')->flatten(1)->keyBy('label');
        $this->assertSame('available', $tables['1']['status']);
        $this->assertSame('occupied', $tables['3']['status']);
        $this->assertSame('flagged', $tables['9']['status']);   // 28 min
        $this->assertSame('urgent', $tables['7']['status']);    // 42 min
        $this->assertSame('idle', $tables['34']['status']);     // opened, no items
        $this->assertSame(18.0, $tables['3']['order']['subtotal']);
        $this->assertSame('Lily', $tables['3']['order']['waiter']);
    }

    public function test_all_tables_groups_orders_by_waiter(): void
    {
        $res = $this->signIn('Eugene')->getJson('/api/tables/all_tables')->assertOk();
        $lily = collect($res->json('waiters'))->firstWhere('name', 'Lily');
        $this->assertCount(3, $lily['orders']);
    }

    public function test_by_waiter_is_manager_only(): void
    {
        $this->signIn('James')->getJson('/api/tables/by_waiter')->assertStatus(403);

        $res = $this->signIn('Kerry')->getJson('/api/tables/by_waiter')->assertOk();
        $eugene = collect($res->json('waiters'))->firstWhere('name', 'Eugene');
        $this->assertSame('22', $eugene['orders'][0]['table_label']);
        $this->assertSame(17.0, $eugene['orders'][0]['total']);
        $this->assertSame('Coleslaw', $eugene['orders'][0]['items'][0]['name']);
    }

    public function test_tabs_list_shows_seeded_tabs(): void
    {
        $res = $this->signIn('James')->getJson('/api/tabs/list')->assertOk();
        $james = collect($res->json('waiters'))->firstWhere('name', 'James');
        $this->assertEqualsCanonicalizing(['kevin', 'michael'], collect($james['tabs'])->pluck('tab_name')->all());
        $this->assertContains(40.0, array_map('floatval', array_column($james['tabs'], 'total'))); // 9 + 2*4 + 4*5.75
    }

    public function test_endpoints_require_login(): void
    {
        foreach (['tables/floorplan', 'tables/all_tables', 'tabs/list', 'takeout/list'] as $path) {
            $this->getJson("/api/{$path}")->assertStatus(401);
        }
    }
}
