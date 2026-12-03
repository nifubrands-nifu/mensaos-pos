<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

/** The Appendix A permission catalogue (reference data). */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('pos.permissions') as $code => $label) {
            Permission::updateOrCreate(['code' => $code], ['label' => $label]);
        }
    }
}
