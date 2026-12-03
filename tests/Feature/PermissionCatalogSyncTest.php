<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Staff;
use App\Services\Sync\StaffApplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** The Back Office owns the permission catalogue: a code this till has never heard of is added, then granted. */
class PermissionCatalogSyncTest extends PosApiTestCase
{
    public function test_unknown_permission_codes_from_the_back_office_are_added_and_applied(): void
    {
        $row = ['code' => 'USR-9', 'name' => 'Owner Person', 'role' => 'manager', 'permissions' => ['F_CHO', 'NEW_BO_RIGHT'], 'pin_hash' => Hash::make('4821'), 'is_active' => true];
        $warn = app(StaffApplier::class)->apply([$row], ['NEW_BO_RIGHT' => 'A right added in the Back Office', 'bad code' => 'ignored']);
        $this->assertSame([], $warn);
        $this->assertSame('A right added in the Back Office', Permission::find('NEW_BO_RIGHT')->label);
        $this->assertNull(Permission::find('bad code'));
        $s = Staff::where('external_code', 'USR-9')->firstOrFail();
        $this->assertTrue($s->hasPermission('NEW_BO_RIGHT'));
        $this->assertSame(2, DB::table('staff_permissions')->where('staff_id', $s->id)->count());
    }

    public function test_without_a_catalogue_unknown_codes_are_still_refused(): void
    {
        $row = ['code' => 'USR-8', 'name' => 'Someone', 'role' => 'server', 'permissions' => ['F_CHO', 'MADE_UP'], 'pin_hash' => Hash::make('4822'), 'is_active' => true];
        $warn = app(StaffApplier::class)->apply([$row]);
        $this->assertCount(1, $warn);
        $this->assertNull(Permission::find('MADE_UP'));
    }
}
