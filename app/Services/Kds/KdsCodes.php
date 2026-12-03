<?php

namespace App\Services\Kds;

use App\Exceptions\ApiException;
use App\Models\Staff;
use App\Services\PinIdentifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Personal KDS codes: one per person, 4 to 6 digits, stored hashed. Five wrong tries on a named person lock that code until a manager resets it;
 * a code typed with no name is rate-limited per screen instead (we cannot know whose code it was meant to be).
 * While `accept_pin` is on, a person without a KDS code can still use their POS PIN, as before.
 */
class KdsCodes
{
    public const MAX_FAILS = 5;

    public function __construct(private readonly PinIdentifier $pins) {}

    public const ROLES = ['chef' => 'Chef', 'head' => 'Head chef'];

    /** Head chef or chef as the Back Office rights say (KDS_MANAGE = head chef, KITCHEN_COOK = chef); a role stored before that is only the fallback. */
    public function role(int $staffId): ?string
    {
        $s = Staff::find($staffId);

        return ($s ? self::roleFromRights($s) : null) ?? DB::table('kds_codes')->where('staff_id', $staffId)->value('role');
    }

    public static function roleFromRights(Staff $s): ?string
    {
        return $s->hasPermission('KDS_MANAGE') ? 'head' : ($s->hasPermission('KITCHEN_COOK') ? 'chef' : null);
    }

    public function hasCode(int $staffId): bool
    {
        return DB::table('kds_codes')->where('staff_id', $staffId)->exists();
    }

    /** Is this person in a kitchen department, as the Back Office (HR) says? Compared by name, ignoring case. */
    public function isKitchen(Staff $s): bool
    {
        $names = array_map(fn ($n) => mb_strtolower(trim((string) $n)), (array) (KdsSettings::get()['kitchen_departments'] ?? []));

        return $s->department_name !== null && in_array(mb_strtolower(trim($s->department_name)), $names, true);
    }

    /** @return list<array<string, mixed>> active people the Back Office put in a kitchen department, with their code state */
    public function kitchenStaff(): array
    {
        $codes = DB::table('kds_codes')->get()->keyBy('staff_id');

        return Staff::where('is_active', true)->whereNotNull('external_code')->whereNotNull('department_name')->orderBy('name')->get()
            ->filter(fn ($s) => $this->isKitchen($s))
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'department' => $s->department_name, 'has_code' => isset($codes[$s->id]), 'role' => self::roleFromRights($s) ?? ($codes[$s->id]->role ?? null), 'locked' => (bool) ($codes[$s->id]->locked_at ?? false)])
            ->values()->all();
    }

    /** A manager gives a kitchen person a code and a role. Other departments are refused: a KDS code is for the kitchen team. */
    public function assign(Staff $staff, string $new, string $role, int $by): void
    {
        if (! $this->isKitchen($staff)) {
            throw new ApiException('Only people the Back Office put in a kitchen department can have a KDS code. Set their department there and let the till sync.', 'NOT_KITCHEN', 422);
        }
        $this->set($staff, $new, isset(self::ROLES[$role]) ? $role : 'chef', $by);
    }

    public function set(Staff $staff, string $new, ?string $role = null, ?int $by = null): void
    {
        if (! preg_match('/^\d{4,6}$/', $new)) {
            throw new ApiException('A KDS code is 4 to 6 digits.', 'BAD_VALUE', 422);
        }
        foreach (DB::table('kds_codes')->where('staff_id', '!=', $staff->id)->get() as $c) {
            if (Hash::check($new, $c->code_hash)) {
                throw new ApiException('That code is taken. Choose another; codes are never shared.', 'CODE_TAKEN', 422);
            }
        }
        DB::table('kds_codes')->updateOrInsert(['staff_id' => $staff->id], ['code_hash' => Hash::make($new), 'failed' => 0, 'locked_at' => null, 'updated_at' => now(), 'created_at' => now()]
            + ($role ? ['role' => $role] : []) + ($by ? ['assigned_by' => $by] : []));
    }

    public function reset(int $staffId): void
    {
        DB::table('kds_codes')->where('staff_id', $staffId)->delete();
    }

    /** @throws ApiException */
    public function identify(string $code, ?int $staffId, string $screen): Staff
    {
        $key = 'kds-fail:'.$screen;
        if ((int) Cache::get($key, 0) >= self::MAX_FAILS) {
            throw new ApiException('Too many wrong codes. Wait a minute and try again.', 'LOCKED', 429);
        }
        $code = trim($code);
        if ($code === '' || ! ctype_digit($code)) {
            throw new ApiException('Enter your code.', 'CODE_INVALID', 401);
        }
        $found = null;
        if ($staffId) {
            $row = DB::table('kds_codes')->where('staff_id', $staffId)->first();
            if ($row && $row->locked_at) {
                throw new ApiException('That code is locked. Ask a manager to reset it.', 'CODE_LOCKED', 423);
            }
            if ($row && Hash::check($code, $row->code_hash)) {
                $found = Staff::where('is_active', true)->find($staffId);
                DB::table('kds_codes')->where('staff_id', $staffId)->update(['failed' => 0]);
            } elseif ($row) {
                $n = $row->failed + 1;
                DB::table('kds_codes')->where('staff_id', $staffId)->update(['failed' => $n, 'locked_at' => $n >= self::MAX_FAILS ? now() : null]);
            }
        } else {
            foreach (DB::table('kds_codes')->whereNull('locked_at')->get() as $row) {
                if (Hash::check($code, $row->code_hash)) {
                    $found = Staff::where('is_active', true)->find($row->staff_id);
                    break;
                }
            }
        }
        if (! $found && KdsSettings::get()['accept_pin'] && ! $staffId) {
            $s = $this->pins->identify($code);
            $found = $s && ! DB::table('kds_codes')->where('staff_id', $s->id)->exists() ? $s : null;      // a person who set a KDS code must use it
        }
        if (! $found) {
            Cache::put($key, (int) Cache::get($key, 0) + 1, (int) config('pos.login_lockout_seconds', 60));
            DB::table('kds_events')->insert(['type' => 'code_rejected', 'staff_id' => $staffId, 'payload' => json_encode(['screen' => $screen]), 'created_at' => now()]);
            throw new ApiException('That code is not right.', 'CODE_INVALID', 401);
        }
        Cache::forget($key);

        return $found;
    }
}
