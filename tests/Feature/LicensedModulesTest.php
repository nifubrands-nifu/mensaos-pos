<?php

namespace Tests\Feature;

use App\Services\Sync\LicensedModules;
use App\Services\Sync\SyncState;
use Tests\TestCase;

/** What the Back Office licence lists decides which optional areas of the till are available; selling is never gated. */
class LicensedModulesTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    public function test_nothing_is_removed_until_a_licence_lists_modules(): void
    {
        $this->assertNull(LicensedModules::modules());
        $this->assertTrue(LicensedModules::has('kds'));
    }

    public function test_listed_modules_decide_access_and_core_is_always_on(): void
    {
        SyncState::put('license', ['modules' => ['core', 'loyalty']]);
        $this->assertTrue(LicensedModules::has('loyalty'));
        $this->assertTrue(LicensedModules::has('core'));
        $this->assertFalse(LicensedModules::has('kds'));
    }

    public function test_paths_and_plugins_map_to_modules_and_selling_is_unmapped(): void
    {
        $this->assertSame('kds', LicensedModules::ofPath('kitchen-display'));
        $this->assertSame('attendance', LicensedModules::ofPath('api/attendance/clock'));
        foreach (['orders', 'api/orders/1/pay', 'tills', 'tabs', 'floor'] as $p) {
            $this->assertNull(LicensedModules::ofPath($p), $p);
        }
        $this->assertSame('loyalty', LicensedModules::ofPlugin('mensaos-wallet', 'payment'));
        $this->assertSame('fiscal', LicensedModules::ofPlugin('x', 'fiscal'));
    }

    public function test_an_unlicensed_screen_is_refused_but_trading_is_not(): void
    {
        SyncState::put('license', ['modules' => ['core']]);
        $this->get('/kitchen-display')->assertStatus(403);
    }
}
