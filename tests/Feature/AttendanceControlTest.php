<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Control and change attendance in the clock station: accept under a rule, force, add, edit, delete, report; each behind its own right. */
class AttendanceControlTest extends PosApiTestCase
{
    private function h_post(string $a, array $b, string $pin = '1234')
    {
        return $this->postJson("/api/attendance/control/$a", $b + ['pin' => $pin]);
    }

    private function closed(string $who, string $in, string $out, bool $manual = false): AttendanceSession
    {
        return AttendanceSession::create(['uuid' => (string) Str::uuid(), 'staff_id' => $this->staff($who)->id, 'clock_in_at' => Carbon::parse($in), 'clock_out_at' => Carbon::parse($out), 'clock_in_source' => 'PIN', 'clock_out_source' => 'PIN', 'active_staff_id' => null, 'is_manual' => $manual]);
    }

    public function test_the_day_view_needs_the_view_right_and_a_valid_pin(): void
    {
        $this->h_post('day', [], '9999')->assertStatus(401);
        $this->h_post('day', [], '2345')->assertStatus(403);   // James holds none of the attendance rights
        $this->h_post('day', [])->assertOk()->assertJsonPath('can.edit', true);
    }

    public function test_an_open_attendance_cannot_be_accepted_until_it_is_closed(): void
    {
        $open = AttendanceSession::where('staff_id', $this->staff('James')->id)->whereNull('clock_out_at')->firstOrFail();
        $this->h_post('accept', ['session_id' => $open->id, 'rule' => 'time'])->assertStatus(409)->assertJsonPath('code', 'OPEN_ATTENDANCE');
        $this->h_post('force', ['staff_id' => $this->staff('James')->id])->assertOk();
        $this->h_post('accept', ['session_id' => $open->id, 'rule' => 'time'])->assertOk();
        $this->assertSame('time', $open->fresh()->accept_rule);
    }

    public function test_by_time_credits_everything_on_schedule_only_the_scheduled_part_and_none_nothing(): void
    {
        $s = $this->closed('Lily', '2026-03-10 08:00', '2026-03-10 18:00');
        \DB::table('attendance_schedules')->insert(['staff_id' => $s->staff_id, 'work_date' => '2026-03-10', 'starts_at' => '2026-03-10 09:00', 'ends_at' => '2026-03-10 17:00', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $this->h_post('accept', ['session_id' => $s->id, 'rule' => 'time'])->assertOk()->assertJsonPath('minutes', 600);
        $this->h_post('accept', ['session_id' => $s->id, 'rule' => 'schedule'])->assertOk()->assertJson(['minutes' => 480]);
        $this->h_post('accept', ['session_id' => $s->id, 'rule' => 'none'])->assertOk()->assertJsonPath('minutes', 0);
        $this->h_post('accept', ['session_id' => $s->id, 'rule' => 'whatever'])->assertStatus(422);
    }

    public function test_more_than_the_working_day_maximum_is_refused(): void
    {
        $s = $this->closed('Lily', '2026-03-10 00:00', '2026-03-10 23:00');
        $this->h_post('accept', ['session_id' => $s->id, 'rule' => 'time'])->assertStatus(422)->assertJsonPath('code', 'OVER_MAX_HOURS');
    }

    public function test_adding_by_hand_needs_the_force_right_or_a_pin_of_someone_who_has_it(): void
    {
        $body = ['staff_id' => $this->staff('Lily')->id, 'start' => '2026-03-09 09:00', 'end' => '2026-03-09 13:00', 'comment' => 'Forgot to clock'];
        $this->h_post('add', $body, '2345')->assertStatus(403);
        $this->h_post('add', $body + ['approver_pin' => '1234'], '2345')->assertStatus(201);   // Kerry holds the right, so her PIN lets James's till add it
        $this->h_post('add', $body)->assertStatus(409)->assertJsonPath('code', 'OVERLAP');
        $this->assertTrue(AttendanceSession::where('staff_id', $this->staff('Lily')->id)->where('is_manual', true)->exists());
    }

    public function test_editing_keeps_the_original_and_needs_a_reason_and_deleting_voids(): void
    {
        $s = $this->closed('Lily', '2026-03-10 09:00', '2026-03-10 17:00');
        $this->h_post('edit', ['session_id' => $s->id, 'start' => '2026-03-10 09:00', 'end' => '2026-03-10 16:00', 'reason' => ''])->assertStatus(422);
        $this->h_post('edit', ['session_id' => $s->id, 'start' => '2026-03-10 09:00', 'end' => '2026-03-10 16:00', 'reason' => 'Left early'])->assertOk();
        $this->assertSame(1, \DB::table('attendance_adjustments')->where('session_id', $s->id)->where('field', 'clock_out_at')->count());
        $this->h_post('delete', ['session_id' => $s->id, 'reason' => 'Entered twice'])->assertOk();
        $this->assertNull(AttendanceSession::find($s->id));
        $this->assertNotNull(AttendanceSession::withoutGlobalScopes()->find($s->id)->voided_at);
    }

    public function test_the_report_totals_hours_and_needs_its_own_right(): void
    {
        $this->closed('Lily', now()->subDay()->format('Y-m-d').' 09:00', now()->subDay()->format('Y-m-d').' 11:00');
        $r = $this->h_post('report', ['from' => now()->subDay()->toDateString(), 'to' => now()->subDay()->toDateString()])->assertOk();
        $this->assertSame(120, $r->json('total_worked_min'));
        \DB::table('staff_permissions')->where('staff_id', $this->staff('Kerry')->id)->where('permission_code', 'ATTENDANCE_REPORT')->delete();
        $this->h_post('report', [])->assertStatus(403);
    }
}
