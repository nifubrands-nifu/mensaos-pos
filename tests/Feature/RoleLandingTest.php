<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Services\ActionRegistry;
use App\Services\Sync\StaffApplier;
use Illuminate\Support\Facades\Hash;

/** A designation decides the screen the till opens on and the advanced-menu buttons a person sees. */
class RoleLandingTest extends PosApiTestCase
{
    private function person(string $code, string $pin, array $perms, ?string $home, ?array $menu): void
    {
        app(StaffApplier::class)->apply([['code' => $code, 'name' => 'P '.$code, 'role' => 'server', 'permissions' => $perms, 'pin_hash' => Hash::make($pin), 'is_active' => true, 'home' => $home, 'menu' => $menu]]);
    }

    public function test_a_waiter_signs_in_on_the_order_type_screen_and_sees_only_the_personal_page_section(): void
    {
        $this->person('EMP-1', '4821', ['F_CHO', 'PAYMENT_TAKE', 'REPORTS_VIEW'], 'orders', ['team.personal_page', 'team.messages', 'nav.orders']);
        $r = $this->postJson('/api/auth/login', ['pin' => '4821', 'clock_in' => true]);
        $r->assertOk()->assertJsonPath('staff.home', 'orders');
        $s = Staff::where('external_code', 'EMP-1')->firstOrFail();
        $a = ActionRegistry::forStaff($s);
        $this->assertSame('enabled', $a['team.personal_page']['state']);
        $this->assertSame('hidden', $a['service.reports']['state'], 'Reports stay hidden although the right is held: the designation limits the menu.');
        $this->assertSame('hidden', $a['cash.close_till']['state']);
        $this->assertSame('enabled', $a['session.lock']['state']);
    }

    public function test_a_hostess_lands_on_the_host_stand_with_only_personal_page_and_the_hostess_button(): void
    {
        $this->person('EMP-2', '5932', ['RESERVATION_MANAGE', 'TABLE_ASSIGN'], 'host', ['team.personal_page', 'guests.host']);
        $this->postJson('/api/auth/login', ['pin' => '5932', 'clock_in' => true])->assertOk()->assertJsonPath('staff.home', 'host');
        $a = ActionRegistry::forStaff(Staff::where('external_code', 'EMP-2')->firstOrFail());
        $this->assertSame('enabled', $a['guests.host']['state']);
        $this->assertSame('hidden', $a['guests.banquets']['state']);
        $this->assertSame('hidden', $a['service.table_assign']['state']);
    }

    public function test_no_limit_means_everything_the_rights_allow_and_a_host_screen_needs_the_right(): void
    {
        $this->person('EMP-3', '6043', ['RESERVATION_MANAGE', 'REPORTS_VIEW'], 'menu', null);
        $a = ActionRegistry::forStaff(Staff::where('external_code', 'EMP-3')->firstOrFail());
        $this->assertSame('enabled', $a['service.reports']['state']);
        $this->person('EMP-4', '7154', ['F_CHO'], 'host', null);   // sent to the host stand without the right: falls back to the menu
        $this->postJson('/api/auth/login', ['pin' => '7154', 'clock_in' => true])->assertOk()->assertJsonPath('staff.home', 'menu');
    }

    public function test_a_screen_outside_the_designations_menu_cannot_be_opened_by_its_address(): void
    {
        $this->get('/reports')->assertOk();   // nobody signed in: the static page is served as before
        $this->person('EMP-7', '8123', ['REPORTS_VIEW', 'DEVICE_MANAGE'], 'orders', ['team.personal_page', 'nav.orders', 'service.reports']);
        $this->postJson('/api/auth/login', ['pin' => '8123', 'clock_in' => true])->assertOk();
        $this->get('/tools')->assertRedirect('/menu');          // Tools is not in this designation's menu
        $this->get('/reports')->assertOk();                      // Reports is
        $this->get('/orders')->assertOk();                       // work screens are never blocked
        $this->person('EMP-8', '8124', ['REPORTS_VIEW'], 'menu', null);   // no limit: everything the rights allow
        $this->postJson('/api/auth/login', ['pin' => '8124', 'clock_in' => true])->assertOk();
        $this->get('/tools')->assertOk();
    }
}
