<?php

namespace Database\Seeders;

use App\Models\Staff;
use Illuminate\Database\Seeder;

/**
 * Assigns each active staff member the default permission bundle for their
 * role (see config/pos.php). A role is just a convenient bundle for seeding —
 * endpoints check staff_permissions, never staff.role.
 */
class StaffPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Staff::where('is_active', true)->get() as $staff) {
            $codes = config('pos.role_permissions.'.$staff->role, []);
            $staff->permissions()->syncWithoutDetaching($codes);
        }
    }
}
