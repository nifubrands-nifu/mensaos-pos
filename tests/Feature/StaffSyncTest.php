<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Services\PinIdentifier;
use App\Services\Sync\Canonical;
use App\Services\Sync\StaffApplier;
use App\Services\Sync\SyncService;
use App\Services\Sync\SyncState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/** Phase 13a: staff and their POS permissions come from the Back Office; revocation reaches the till. */
class StaffSyncTest extends PosApiTestCase
{
    private function entry(string $code, string $name, string $pin, bool $active = true, array $perms = ['F_CHO', 'PAYMENT_TAKE'], string $role = 'server'): array
    {
        return ['code' => $code, 'name' => $name, 'role' => $role, 'permissions' => $active ? $perms : [], 'pin_hash' => $active ? Hash::make($pin) : null, 'is_active' => $active];
    }

    private function feed(array $staff): array
    {
        return ['ok' => true, 'up_to_date' => false, 'checksum' => Canonical::checksum($staff), 'staff' => $staff];
    }

    private function configure(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
    }

    public function test_a_listed_person_is_created_and_can_sign_in_with_the_synced_pin(): void
    {
        app(StaffApplier::class)->apply([$this->entry('EMP-00001', 'Amina Otieno', '4821')]);
        $s = Staff::where('external_code', 'EMP-00001')->firstOrFail();
        $this->assertTrue($s->is_active);
        $this->assertEqualsCanonicalizing(['F_CHO', 'PAYMENT_TAKE'], $s->permissionCodes());
        $this->assertSame($s->id, app(PinIdentifier::class)->identify('4821')?->id);
        $this->assertNull(app(PinIdentifier::class)->identify('0000'));
    }

    public function test_repeating_a_list_changes_nothing_and_a_change_updates_in_place(): void
    {
        $a = new StaffApplier;
        $list = [$this->entry('EMP-00001', 'Amina Otieno', '4821')];
        $a->apply($list);
        $a->apply($list);
        $this->assertSame(1, Staff::where('external_code', 'EMP-00001')->count());
        $a->apply([$this->entry('EMP-00001', 'Amina O. Otieno', '4821', true, ['F_CHO'], 'manager')]);
        $s = Staff::where('external_code', 'EMP-00001')->first();
        $this->assertSame('Amina O. Otieno', $s->name);
        $this->assertSame('manager', $s->role);
        $this->assertSame(['F_CHO'], $s->permissionCodes());
    }

    public function test_revocation_switches_off_strips_permissions_and_ends_sessions(): void
    {
        $a = new StaffApplier;
        $a->apply([$this->entry('EMP-00001', 'Amina Otieno', '4821')]);
        $s = Staff::where('external_code', 'EMP-00001')->first();
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $s->id, 'payload' => '', 'last_activity' => time()]);
        $a->apply([$this->entry('EMP-00001', 'Amina Otieno', '', false)]);
        $s->refresh();
        $this->assertFalse($s->is_active);
        $this->assertSame([], $s->permissionCodes());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $s->id)->count());
        $this->assertNull(app(PinIdentifier::class)->identify('4821'));
    }

    public function test_someone_no_longer_listed_is_switched_off_but_local_staff_are_untouched(): void
    {
        $a = new StaffApplier;
        $a->apply([$this->entry('EMP-00001', 'Amina Otieno', '4821'), $this->entry('EMP-00002', 'Brian Kamau', '7302')]);
        $kerryActive = Staff::where('name', 'Kerry')->value('is_active');
        $a->apply([$this->entry('EMP-00002', 'Brian Kamau', '7302')]);
        $this->assertFalse((bool) Staff::where('external_code', 'EMP-00001')->value('is_active'));
        $this->assertTrue((bool) Staff::where('external_code', 'EMP-00002')->value('is_active'));
        $this->assertSame($kerryActive, Staff::where('name', 'Kerry')->value('is_active'));
        $a->apply([]);   // an empty list switches off every Back Office person, never a local one
        $this->assertSame(0, Staff::whereNotNull('external_code')->where('is_active', true)->count());
        $this->assertSame($kerryActive, Staff::where('name', 'Kerry')->value('is_active'));
    }

    public function test_unknown_permissions_are_reported_and_an_unlisted_inactive_person_is_not_created(): void
    {
        $w = (new StaffApplier)->apply([$this->entry('EMP-00001', 'Amina Otieno', '4821', true, ['F_CHO', 'MADE_UP']), $this->entry('EMP-00009', 'Gone Person', '', false)]);
        $this->assertCount(1, $w);
        $this->assertStringContainsString('MADE_UP', $w[0]);
        $this->assertSame(['F_CHO'], Staff::where('external_code', 'EMP-00001')->first()->permissionCodes());
        $this->assertNull(Staff::where('external_code', 'EMP-00009')->first());
    }

    public function test_the_pull_verifies_the_checksum_and_remembers_it(): void
    {
        $this->configure();
        $staff = [$this->entry('EMP-00001', 'Amina Otieno', '4821')];
        $this->fakeHttp(['bo.test/api/v1/sync/staff*' => Http::response($this->feed($staff))]);
        $r = app(SyncService::class)->pullStaff();
        $this->assertTrue($r['ok']);
        $this->assertSame(1, Staff::where('external_code', 'EMP-00001')->count());
        $this->assertSame(Canonical::checksum($staff), SyncState::get('staff_checksum'));
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer bo_secret') && str_contains($req->url(), 'terminal=T1'));
        // unchanged: confirms the people as current without rewriting them
        $this->fakeHttp(['bo.test/api/v1/sync/staff*' => Http::response(['ok' => true, 'up_to_date' => true])]);
        $this->assertTrue(app(SyncService::class)->pullStaff()['ok']);
        // damaged in transit: nothing applied
        $bad = $this->feed([$this->entry('EMP-00003', 'Bad Data', '1357')]);
        $bad['checksum'] = str_repeat('a', 64);
        $this->fakeHttp(['bo.test/api/v1/sync/staff*' => Http::response($bad)]);
        $r = app(SyncService::class)->pullStaff();
        $this->assertFalse($r['ok']);
        $this->assertNull(Staff::where('external_code', 'EMP-00003')->first());
    }

    public function test_an_unreachable_back_office_leaves_the_last_list_in_force(): void
    {
        $this->configure();
        (new StaffApplier)->apply([$this->entry('EMP-00001', 'Amina Otieno', '4821')]);
        $this->fakeHttp(fn () => throw new \Illuminate\Http\Client\ConnectionException('offline'));
        $this->assertFalse(app(SyncService::class)->pullStaff()['ok']);
        $this->assertTrue((bool) Staff::where('external_code', 'EMP-00001')->value('is_active'));
        $this->assertNotNull(app(PinIdentifier::class)->identify('4821'));
    }

    public function test_the_offline_expiry_policy_locks_out_synced_staff_only(): void
    {
        (new StaffApplier)->apply([$this->entry('EMP-00001', 'Amina Otieno', '4821')]);
        config(['pos.sync.staff_max_age_hours' => 72]);
        $this->assertNotNull(app(PinIdentifier::class)->identify('4821'));
        Staff::where('external_code', 'EMP-00001')->update(['synced_at' => now()->subHours(100)]);
        $this->assertNull(app(PinIdentifier::class)->identify('4821'));
        $kerry = Staff::where('name', 'Kerry')->firstOrFail();
        $kerry->update(['pin_hash' => Hash::make('2468')]);
        $this->assertSame($kerry->id, app(PinIdentifier::class)->identify('2468')?->id);   // a local person is never expired
        config(['pos.sync.staff_max_age_hours' => 0]);
        $this->assertNotNull(app(PinIdentifier::class)->identify('4821'));
    }

    public function test_clock_events_are_queued_for_the_back_office_with_the_employee_code(): void
    {
        $this->configure();
        (new StaffApplier)->apply([$this->entry('EMP-00001', 'Amina Otieno', '4821')]);
        $s = Staff::where('external_code', 'EMP-00001')->firstOrFail();
        $svc = app(\App\Services\Attendance\AttendanceService::class);
        $svc->record($s->id, 'CLOCK_IN');
        $svc->record($s->id, 'CLOCK_OUT');
        $rows = DB::table('sync_outbox')->whereIn('type', ['attendance.clock_in', 'attendance.clock_out'])->orderBy('id')->get();
        $this->assertSame(['attendance.clock_in', 'attendance.clock_out'], $rows->pluck('type')->all());
        $a = json_decode($rows[0]->payload, true);
        $b = json_decode($rows[1]->payload, true);
        $this->assertSame('EMP-00001', $a['employee_code']);
        $this->assertSame($a['session_id'], $b['session_id']);
        $this->assertNotEmpty($a['at']);
    }
}
