<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Services\Attendance\AttendanceService;
use App\Services\Hub\Pairing;
use Illuminate\Support\Facades\DB;

/** The clock-in station at /clock/: PIN, breaks, who is here, my week, and the rule that signing in still needs a clock-in. */
class AttendanceStationTest extends PosApiTestCase
{
    private const LAN = ['REMOTE_ADDR' => '192.168.1.60'];

    private function out(string $name): void
    {
        app(AttendanceService::class)->record($this->staff($name)->id, AttendanceEvent::CLOCK_OUT);
    }

    public function test_a_clock_screen_pairs_and_the_page_is_served(): void
    {
        $code = Pairing::newCode('clock', null);
        $this->withServerVariables(self::LAN)->postJson('/api/hub/pair', ['code' => $code, 'name' => 'Staff door'])->assertOk()->assertJsonPath('device.kind', 'clock');
        $this->assertFileExists(public_path('clock/index.html'));
        $this->assertFileExists(public_path('clock/app.js'));
    }

    public function test_an_unpaired_machine_on_the_network_cannot_clock(): void
    {
        $this->withServerVariables(self::LAN)->postJson('/api/attendance/clock-in', ['pin' => '4567'])->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
    }

    public function test_breaks_subtract_from_worked_time_and_clock_out_ends_a_running_break(): void
    {
        $this->out('Lily');
        $this->postJson('/api/attendance/break-start', ['pin' => '4567'])->assertStatus(409)->assertJsonPath('code', 'NOT_CLOCKED_IN');
        $this->postJson('/api/attendance/clock-in', ['pin' => '4567'])->assertOk();
        $this->postJson('/api/attendance/break-end', ['pin' => '4567'])->assertStatus(409)->assertJsonPath('code', 'NOT_ON_BREAK');
        $this->postJson('/api/attendance/break-start', ['pin' => '4567', 'kind' => 'rest'])->assertOk()->assertJsonPath('on_break.kind', 'rest');
        $this->postJson('/api/attendance/break-start', ['pin' => '4567'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_ON_BREAK');
        $this->getJson('/api/attendance/board')->assertOk()->assertJsonFragment(['on_break' => true]);
        DB::table('attendance_breaks')->update(['started_at' => now()->subMinutes(30)]);
        DB::table('attendance_sessions')->whereNull('clock_out_at')->update(['clock_in_at' => now()->subHours(4)]);
        $w = $this->postJson('/api/attendance/week', ['pin' => '4567'])->assertOk()->json('week');
        $this->assertSame(30, $w['break_min']);
        $this->assertSame(210, $w['total_min']);
        $this->postJson('/api/attendance/clock-out', ['pin' => '4567', 'confirm' => true])->assertOk();
        $this->assertSame(0, DB::table('attendance_breaks')->whereNull('ended_at')->count());
    }

    public function test_signing_in_to_the_till_still_needs_a_clock_in(): void
    {
        $this->out('Lily');
        $this->postJson('/api/auth/login', ['pin' => '4567'])->assertStatus(403)->assertJsonPath('code', 'ATTENDANCE_REQUIRED')->assertJsonPath('error', 'Please clock in first.');
        $this->postJson('/api/attendance/clock-in', ['pin' => '4567'])->assertOk();
        $this->postJson('/api/auth/login', ['pin' => '4567'])->assertOk();
    }
}
