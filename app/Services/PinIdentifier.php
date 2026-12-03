<?php

namespace App\Services;

use App\Models\Staff;
use Illuminate\Support\Facades\Hash;

/**
 * Resolves a PIN to an active staff member. PINs are stored only as bcrypt
 * hashes and are not unique-indexed, so every active member is checked.
 * Shared by POS sign-in and attendance so both identify people the same way.
 */
class PinIdentifier
{
    public function identify(string $pin): ?Staff
    {
        if ($pin === '' || ! ctype_digit($pin)) {
            return null;
        }

        // A person synced from the Back Office stops signing in if the Back Office has not confirmed them within the allowed hours (0 = no limit).
        $max = (int) config('pos.sync.staff_max_age_hours', 0);

        return Staff::query()->where('is_active', true)->get()
            ->filter(fn (Staff $s) => $max <= 0 || ! $s->external_code || ($s->synced_at && $s->synced_at->gt(now()->subHours($max))))
            ->first(fn (Staff $s) => Hash::check($pin, $s->pin_hash));
    }
}
