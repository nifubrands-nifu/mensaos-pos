<?php

namespace Tests\Feature;

use App\Services\Hub\Pairing;

/** Dispatch and the Order Status Board run as paired LAN stations, and the main menu opens the three station apps. */
class StationScreensTest extends PosApiTestCase
{
    private const LAN = ['REMOTE_ADDR' => '192.168.1.70'];

    public function test_dispatch_and_status_screens_pair_and_have_their_pages(): void
    {
        foreach (['dispatch' => '/dispatch/', 'board' => '/status/'] as $kind => $home) {
            $code = Pairing::newCode($kind, null);
            $this->withServerVariables(self::LAN)->postJson('/api/hub/pair', ['code' => $code, 'name' => 'Screen '.$kind])->assertOk()->assertJsonPath('device.kind', $kind);
            $this->assertFileExists(public_path(trim($home, '/').'/index.html'));
            $this->assertFileExists(public_path(trim($home, '/').'/app.js'));
            $this->assertStringContainsString($home, (string) file_get_contents(resource_path('pages/pair.html')));
        }
    }

    public function test_an_unpaired_machine_cannot_read_the_status_board_but_the_till_itself_can(): void
    {
        $this->withServerVariables(self::LAN)->getJson('/api/station/status')->assertStatus(401);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);   // server variables stay set for the rest of the test
        $this->getJson('/api/station/status')->assertOk()->assertJsonStructure(['ok', 'server_time', 'steps' => ['collection', 'delivery'], 'orders']);
    }

    public function test_the_status_feed_carries_only_what_a_guest_may_see(): void
    {
        $r = $this->getJson('/api/station/status')->assertOk()->json();
        $this->assertSame([], $r['orders']);
        $src = (string) file_get_contents(app_path('Services/Kitchen/DelcoSteps.php'));
        $this->assertStringNotContainsString("'waiter'", substr($src, strpos($src, 'public function board')));      // no staff, items or tables leave through the board
    }

    public function test_the_main_menu_links_to_the_three_station_apps(): void
    {
        $this->assertSame('/kds/', config('pos.dashboard_actions')['service.kitchen']['href'] ?? null);
        $this->assertSame('/dispatch/', config('pos.dashboard_actions')['service.dispatch']['href'] ?? null);
        $this->assertSame('/status/', config('pos.dashboard_actions')['service.status_board']['href'] ?? null);
        $menu = (string) file_get_contents(resource_path('pages/menu.html'));
        foreach (['"/kds/"', '"/dispatch/"', '"/status/"'] as $h) {
            $this->assertStringContainsString('data-href='.$h, $menu);
        }
        $this->assertStringNotContainsString('kitchen-display', $menu);
    }
    public function test_the_dispatch_screen_can_be_limited_to_one_station(): void
    {
        $js = (string) file_get_contents(public_path('dispatch/app.js'));
        $this->assertStringContainsString("'board' + (S.place ?", $js, 'the board is asked for one station when one is chosen');
        $this->assertStringContainsString("get('place')", $js, '/dispatch/?place=BAR opens the screen for the bar');
        \App\Models\Catalog\ProductionPlace::create(['code' => 'bar', 'name' => 'Bar', 'kds_station' => true]);
        $this->assertSame(0, \App\Services\Kitchen\KitchenService::placeFilter('none'));
        $this->assertGreaterThan(0, \App\Services\Kitchen\KitchenService::placeFilter('bar'));
    }
}
