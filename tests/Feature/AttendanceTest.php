<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Hash;
use LogicException;

/** Mirrors the acceptance table in the menu Amendment Guide §8. */
class AttendanceTest extends PosApiTestCase
{
    protected bool $demoOrders = true;

    private function clockOutDirect(string $name): void
    {
        app(AttendanceService::class)->record($this->staff($name)->id, AttendanceEvent::CLOCK_OUT);
    }

    public function test_correct_pin_but_not_clocked_in_is_blocked(): void
    {
        $this->clockOutDirect('Lily');

        $this->postJson('/api/auth/login', ['pin' => '4567'])
            ->assertStatus(403)
            ->assertJson(['ok' => false, 'code' => 'ATTENDANCE_REQUIRED', 'error' => 'Please clock in first.']);

        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', [
            'event_type' => 'pos_access_denied', 'actor_staff_id' => $this->staff('Lily')->id,
        ]);
    }

    public function test_clock_in_with_pin_makes_the_employee_eligible_for_pos(): void
    {
        $this->clockOutDirect('Lily');

        $this->postJson('/api/attendance/clock-in', ['pin' => '4567'])
            ->assertOk()
            ->assertJsonPath('status', 'clocked_in')
            ->assertJsonPath('already', false);

        $this->postJson('/api/auth/login', ['pin' => '4567'])
            ->assertOk()->assertJsonPath('staff.name', 'Lily');
        $this->assertAuthenticatedAs($this->staff('Lily'));
        $this->assertDatabaseHas('audit_log', ['event_type' => 'pos_session_started']);
    }

    public function test_clocking_in_twice_never_creates_a_second_active_session(): void
    {
        $this->clockOutDirect('Lily');
        $this->postJson('/api/attendance/clock-in', ['pin' => '4567'])->assertOk();

        $this->postJson('/api/attendance/clock-in', ['pin' => '4567'])
            ->assertOk()
            ->assertJsonPath('already', true)
            ->assertJsonPath('status', 'clocked_in')
            ->assertJsonPath('message', 'You are already clocked in.');

        $this->assertSame(1, AttendanceSession::where('staff_id', $this->staff('Lily')->id)
            ->whereNull('clock_out_at')->count());
    }

    public function test_database_refuses_two_open_sessions_for_one_employee(): void
    {
        $lily = $this->staff('Lily'); // already clocked in by the seeder

        $this->expectException(UniqueConstraintViolationException::class);
        AttendanceSession::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'staff_id' => $lily->id,
            'clock_in_at' => now(),
            'active_staff_id' => $lily->id,
        ]);
    }

    public function test_clock_out_closes_attendance_and_ends_the_pos_session(): void
    {
        $this->postJson('/api/auth/login', ['pin' => '4567'])->assertOk();
        $this->getJson('/api/tabs/list')->assertOk();

        $this->postJson('/api/attendance/clock-out', ['pin' => '4567', 'confirm' => true])
            ->assertOk()->assertJsonPath('status', 'clocked_out');

        $this->assertNull(app(AttendanceService::class)->activeSession($this->staff('Lily')->id));

        // The very next POS request is refused...
        $this->getJson('/api/tabs/list')
            ->assertStatus(401)
            ->assertJson(['ok' => false, 'code' => 'ATTENDANCE_REQUIRED']);
        $this->assertGuest();

        // ...and signing back in requires clocking in again.
        $this->postJson('/api/auth/login', ['pin' => '4567'])->assertStatus(403);
    }

    public function test_pos_session_rows_are_deleted_on_clock_out_with_the_database_driver(): void
    {
        config(['session.driver' => 'database']);
        $lily = $this->staff('Lily');
        \Illuminate\Support\Facades\DB::table('sessions')->insert([
            ['id' => 'a', 'user_id' => $lily->id, 'payload' => 'x', 'last_activity' => time()],
            ['id' => 'b', 'user_id' => $this->staff('James')->id, 'payload' => 'x', 'last_activity' => time()],
        ]);

        $this->assertSame(1, app(AttendanceService::class)->invalidatePosSessions($lily->id));
        $this->assertDatabaseMissing('sessions', ['id' => 'a']);
        $this->assertDatabaseHas('sessions', ['id' => 'b']);
    }

    public function test_forged_or_stale_session_state_is_rejected_by_the_server(): void
    {
        $this->signIn('James')->withSession(['attendance_session_id' => 99999])
            ->getJson('/api/tabs/list')
            ->assertStatus(401)->assertJson(['code' => 'ATTENDANCE_REQUIRED']);

        // Someone else's attendance session id does not count either.
        $other = app(AttendanceService::class)->activeSession($this->staff('Eugene')->id);
        $this->signIn('James')->withSession(['attendance_session_id' => $other->id])
            ->getJson('/api/tabs/list')
            ->assertStatus(401)->assertJson(['code' => 'ATTENDANCE_REQUIRED']);
    }

    public function test_attendance_pin_errors_and_throttle(): void
    {
        $this->postJson('/api/attendance/status', ['pin' => '0000'])
            ->assertStatus(401)->assertJson(['ok' => false, 'error' => 'Incorrect PIN.']);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/attendance/clock-in', ['pin' => '0000'])->assertStatus(401);
        }
        // Five wrong attempts in: even the right PIN waits out the cooldown.
        $this->postJson('/api/attendance/clock-in', ['pin' => '1234'])->assertStatus(429);
    }

    public function test_clock_out_when_not_clocked_in(): void
    {
        $this->clockOutDirect('Kerry');
        $this->postJson('/api/attendance/clock-out', ['pin' => '1234'])
            ->assertStatus(409)->assertJson(['code' => 'NOT_CLOCKED_IN']);
    }

    public function test_open_orders_policy_on_clock_out(): void
    {
        // James has two open tabs plus a table order.
        $this->postJson('/api/attendance/status', ['pin' => '2345'])->assertJsonPath('open_orders', 3);

        $this->postJson('/api/attendance/clock-out', ['pin' => '2345'])
            ->assertStatus(409)->assertJson(['code' => 'OPEN_ORDERS_CONFIRM']);
        $this->assertNotNull(app(AttendanceService::class)->activeSession($this->staff('James')->id));

        config(['pos.attendance.open_orders_on_clock_out' => 'block']);
        $this->postJson('/api/attendance/clock-out', ['pin' => '2345', 'confirm' => true])
            ->assertStatus(409)->assertJson(['code' => 'OPEN_ORDERS']);

        config(['pos.attendance.open_orders_on_clock_out' => 'allow']);
        $this->postJson('/api/attendance/clock-out', ['pin' => '2345'])
            ->assertOk()->assertJsonPath('status', 'clocked_out');
    }

    public function test_events_are_recorded_immutably_and_audited(): void
    {
        $this->clockOutDirect('Kerry');
        $this->postJson('/api/attendance/clock-in', ['pin' => '1234'])->assertOk();

        $events = AttendanceEvent::where('staff_id', $this->staff('Kerry')->id)->orderBy('id')->get();
        $this->assertSame(['CLOCK_IN', 'CLOCK_OUT', 'CLOCK_IN'], $events->pluck('event')->all());
        $this->assertSame('PIN', $events->last()->source);

        $this->assertTrue(AuditLog::where('event_type', 'attendance_clock_in')->exists());
        $this->assertTrue(AuditLog::where('event_type', 'attendance_clock_out')->exists());

        $this->expectException(LogicException::class);
        $events->first()->update(['source' => 'EDITED']);
    }

    public function test_normalised_events_from_other_sources_feed_the_same_service(): void
    {
        $this->clockOutDirect('Lily');
        $at = now()->subHour();

        $out = app(AttendanceService::class)->record(
            $this->staff('Lily')->id, AttendanceEvent::CLOCK_IN, 'ZKTECO', $at, ['device' => 'zk-01']
        );

        $this->assertSame(AttendanceService::CLOCKED_IN, $out['result']);
        $this->assertSame('ZKTECO', $out['session']->clock_in_source);
        $this->postJson('/api/auth/login', ['pin' => '4567'])->assertOk();
    }

    public function test_waiter_lists_follow_attendance_sessions(): void
    {
        $zed = Staff::create(['name' => 'Zed', 'role' => 'server', 'pin_hash' => Hash::make('5678')]);
        $names = fn () => collect($this->signIn('James')->getJson('/api/tabs/list')->json('waiters'))->pluck('name');

        $this->assertNotContains('Zed', $names());

        $this->postJson('/api/attendance/clock-in', ['pin' => '5678'])->assertOk();
        $this->assertContains('Zed', $names());

        $this->postJson('/api/attendance/clock-out', ['pin' => '5678'])->assertOk();
        $this->assertNotContains('Zed', $names());
    }

    public function test_me_reports_clock_in_time(): void
    {
        $this->postJson('/api/auth/login', ['pin' => '2345'])->assertOk();
        $res = $this->getJson('/api/auth/me')->assertOk();
        $this->assertNotNull($res->json('attendance.clocked_in_at'));
    }

    public function test_menu_page_no_longer_carries_attendance_controls(): void
    {
        $html = file_get_contents(resource_path('pages/menu.html'));
        $js = file_get_contents(public_path('assets/js/menu.js'));

        foreach (['Clock out', 'Edit attendance', 'Documents', 'New document'] as $label) {
            $this->assertStringNotContainsString($label, $html, "menu still shows [{$label}]");
        }
        $this->assertStringNotContainsString('attendance/', $js);
        $this->assertFileExists(resource_path('pages/attendance.html'));
        $this->assertStringNotContainsString('order-screen', file_get_contents(resource_path('pages/attendance.html')));
    }

    public function test_clock_in_and_sign_in_in_one_step_is_the_same_clock_in(): void
    {
        $this->clockOutDirect('Lily');

        $this->postJson('/api/auth/login', ['pin' => '4567', 'clock_in' => true])->assertOk()->assertJson(['ok' => true]);

        $this->assertAuthenticated();
        $this->assertNotNull(app(AttendanceService::class)->activeSession($this->staff('Lily')->id));
        $this->assertDatabaseHas('attendance_events', ['staff_id' => $this->staff('Lily')->id, 'event' => 'CLOCK_IN', 'source' => 'PIN']);
    }

    public function test_a_wrong_pin_never_clocks_anyone_in(): void
    {
        $this->clockOutDirect('Lily');
        $before = AttendanceSession::count();

        $this->postJson('/api/auth/login', ['pin' => '0000', 'clock_in' => true])->assertStatus(401);

        $this->assertSame($before, AttendanceSession::count());
    }

    public function test_attendance_status_says_how_many_clock_entries_still_wait_for_the_back_office(): void
    {
        $this->clockOutDirect('Lily');

        $this->postJson('/api/attendance/status', ['pin' => '4567'])->assertOk()->assertJsonStructure(['pending_sync']);
    }
}
