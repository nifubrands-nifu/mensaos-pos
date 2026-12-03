<?php

namespace Tests\Feature;

class DashboardTest extends PosApiTestCase
{
    public function test_actions_require_authentication(): void
    {
        $this->getJson('/api/dashboard/actions')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_registry_ids_and_menu_html_match_exactly(): void
    {
        $html = file_get_contents(resource_path('pages/menu.html'));
        preg_match_all('/data-action="([a-z_.]+)"/', $html, $m);
        $inHtml = array_unique($m[1]);
        $inConfig = array_keys(config('pos.dashboard_actions'));

        $this->assertEqualsCanonicalizing($inConfig, $inHtml);
        $this->assertStringNotContainsString('onclick=', $html);
    }

    public function test_manager_sees_planned_actions_disabled_and_exit_disabled(): void
    {
        $a = $this->signIn('Kerry')->getJson('/api/dashboard/actions')->assertOk()->json('actions');

        $this->assertSame('enabled', $a['guests.banquets']['state']);
        $this->assertSame('enabled', $a['cash.deposit']['state']);
        $this->assertSame('enabled', $a['cash.closed_orders']['state']);
        $this->assertSame('order-lists?view=closed', $a['cash.closed_orders']['href']);
        $this->assertArrayNotHasKey('employees.substitute_card', $a, 'card substitution was removed');
        $this->assertSame('disabled', $a['nav.exit_windows']['state']);
        $this->assertSame('enabled', $a['session.lock']['state']);
        $this->assertSame('enabled', $a['service.quick_receipt']['state']);
    }

    public function test_server_does_not_see_manager_only_actions(): void
    {
        $a = $this->signIn('James')->getJson('/api/dashboard/actions')->assertOk()->json('actions');

        $this->assertSame('hidden', $a['cash.deposit']['state']);
        $this->assertSame('hidden', $a['nav.exit_windows']['state']);
        $this->assertSame('enabled', $a['nav.orders']['state']);
        $this->assertSame('hidden', $a['service.quick_receipt']['state']);
    }

    public function test_permissions_me_lists_codes_and_the_registry_is_complete(): void
    {
        $this->assertGreaterThanOrEqual(23, count(config('pos.permissions')));
        $codes = $this->signIn('James')->getJson('/api/permissions/me')->assertOk()->json('permissions');
        $this->assertContains('F_CHO', $codes);
        $this->assertNotContains('AUDIT_VIEW', $codes);
    }
}
