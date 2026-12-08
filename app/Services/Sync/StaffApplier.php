<?php

namespace App\Services\Sync;

use App\Models\Permission;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Applies the staff list the Back Office says may sign in at this site.
 *
 * Only people that came from the Back Office (they carry its employee number in external_code) are managed here: a person created on this
 * POS is never touched. A listed person is created or updated (name, base role, PIN hash, permissions). A listed person marked inactive, and any
 * Back Office person no longer listed, is switched off, loses every permission and has their open sessions ended. Repeating a list changes nothing.
 */
class StaffApplier
{
    /** @param list<array<string, mixed>> $staff @param array<string, string> $catalog code => label @return list<string> warnings */
    public function apply(array $staff, array $catalog = []): array
    {
        $warnings = [];
        // The Back Office owns the permission catalogue: codes it knows that this till does not are added, so rights never depend on a till update.
        foreach ($catalog as $code => $label) {
            if (is_string($code) && preg_match('/^[A-Z0-9_]{2,64}$/', $code)) {
                Permission::updateOrCreate(['code' => $code], ['label' => mb_substr((string) $label, 0, 120)]);
            }
        }
        $known = Permission::pluck('code')->all();
        $roles = array_keys((array) config('pos.role_permissions', []));
        $seen = [];
        $feed = array_values(array_filter(array_map(fn ($r) => trim((string) ($r['code'] ?? '')), $staff)));
        DB::transaction(function () use ($staff, $known, $roles, $feed, &$warnings, &$seen) {
            foreach ($staff as $row) {
                $code = trim((string) ($row['code'] ?? ''));
                $name = trim((string) ($row['name'] ?? ''));
                if ($code === '' || $name === '') {
                    $warnings[] = 'A staff entry without a code or name was skipped.';
                    continue;
                }
                $seen[] = $code;
                $active = (bool) ($row['is_active'] ?? false) && (! empty($row['pin_hash']) || ! empty($row['password_hash']));
                $s = Staff::where('external_code', $code)->first();
                $username = trim((string) ($row['username'] ?? ''));
                if (! $s && $username !== '') {
                    // The default Admin exists locally from the first install: adopt it by username instead of creating a second one.
                    // Also adopt one left by another back office (a different code that this feed does not list), so the username never collides.
                    $s = Staff::where('username', $username)->where(fn ($q) => $q->whereNull('external_code')->orWhereNotIn('external_code', $feed))->first();
                }
                if (! $s && ! $active) {
                    continue;   // nothing to revoke here
                }
                $role = in_array($row['role'] ?? '', $roles, true) ? $row['role'] : 'server';
                $dept = is_array($row['department'] ?? null) ? $row['department'] : null;
                $data = ['name' => mb_substr($name, 0, 80), 'role' => $role, 'is_active' => $active, 'synced_at' => now(),
                    'department_code' => $dept ? mb_substr((string) ($dept['code'] ?? ''), 0, 8) ?: null : null, 'department_name' => $dept ? mb_substr((string) ($dept['name'] ?? ''), 0, 80) ?: null : null];
                $home = (string) ($row['home'] ?? '');
                $data['home_screen'] = isset(Staff::HOMES[$home]) ? $home : null;
                $menu = $row['menu'] ?? null;
                $data['menu_scope'] = is_array($menu) ? array_values(array_filter($menu, fn ($m) => is_string($m) && preg_match('/^[a-z_]+\.[a-z_]+$/', $m))) : null;
                $data['settle_extra'] = (bool) ($row['settle_extra'] ?? false);
                $data['settle_override'] = (bool) ($row['settle_override'] ?? false);
                if (! empty($row['pin_hash'])) {
                    $data['pin_hash'] = (string) $row['pin_hash'];
                }
                if ($username !== '' && ! empty($row['password_hash'])) {
                    $data += ['username' => mb_substr($username, 0, 60), 'password_hash' => (string) $row['password_hash'], 'attendance_exempt' => (bool) ($row['attendance_exempt'] ?? false)];
                } elseif ($username === '') {
                    $data += ['username' => null, 'password_hash' => null, 'attendance_exempt' => false];
                }
                if ($s) {
                    $s->forceFill($data + (($s->external_code ?? '') !== $code ? ['external_code' => $code] : []))->save();
                } else {
                    $s = new Staff;
                    $s->forceFill($data + ['external_code' => $code] + (empty($data['pin_hash']) ? ['pin_hash' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(40))] : []))->save();
                }
                $codes = [];
                foreach ($active ? (array) ($row['permissions'] ?? []) : [] as $p) {
                    in_array($p, $known, true) ? $codes[] = $p : $warnings[] = "$name: unknown permission $p was not applied.";
                }
                $this->setPermissions($s->id, array_values(array_unique($codes)));
                if (! $active) {
                    $this->endSessions($s->id);
                }
            }
            foreach (Staff::whereNotNull('external_code')->whereNotIn('external_code', $seen ?: [''])->where('is_active', true)->get() as $s) {
                $s->forceFill(['is_active' => false, 'synced_at' => now()])->save();
                $this->setPermissions($s->id, []);
                $this->endSessions($s->id);
            }
        });

        return $warnings;
    }

    /** @param list<string> $codes */
    private function setPermissions(int $staffId, array $codes): void
    {
        DB::table('staff_permissions')->where('staff_id', $staffId)->delete();
        foreach ($codes as $c) {
            DB::table('staff_permissions')->insert(['staff_id' => $staffId, 'permission_code' => $c]);
        }
    }

    private function endSessions(int $staffId): void
    {
        if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $staffId)->delete();
        }
    }
}
