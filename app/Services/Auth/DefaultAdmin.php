<?php

namespace App\Services\Auth;

use App\Models\Permission;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The default Admin every deployment has: username Admin, password Mentoruser@47 (public knowledge, so change it).
 * Same credentials as the Back Office. NOT called by the application any more: the till never creates a user of its own, the System Admin arrives from the Back Office staff list (this class only stays for the adoption of a local Admin left by an older install, and for tests). Created locally so a brand-new till can be used before its first sync; when the staff list
 * arrives from the Back Office the same username is adopted (not duplicated) and the Back Office password hash takes over.
 */
final class DefaultAdmin
{
    public const USERNAME = 'Admin';

    public const PASSWORD = 'Mentoruser@47';

    public static function ensure(): ?Staff
    {
        if (! Schema::hasTable('staff') || ! Schema::hasColumn('staff', 'username')) {
            return null;
        }
        $s = Staff::where('username', self::USERNAME)->first();
        if (! $s) {
            $s = new Staff;
            $s->forceFill(['name' => 'Admin', 'role' => 'manager', 'username' => self::USERNAME, 'password_hash' => Hash::make(self::PASSWORD),
                'pin_hash' => Hash::make(Str::random(40)),            // no PIN: nobody can guess this, the Admin signs in with the password
                'is_active' => true, 'attendance_exempt' => true])->save();
        } elseif (! $s->is_active || ! $s->attendance_exempt) {
            $s->forceFill(['is_active' => true, 'attendance_exempt' => true])->save();
        }
        DB::table('staff_permissions')->where('staff_id', $s->id)->delete();
        foreach (Permission::pluck('code') as $code) {
            DB::table('staff_permissions')->insert(['staff_id' => $s->id, 'permission_code' => $code]);
        }

        return $s;
    }
}
