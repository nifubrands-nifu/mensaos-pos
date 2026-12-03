<?php

namespace Database\Seeders;

use App\Models\Staff;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class StaffSeeder extends Seeder
{
    /** name => [role, demo PIN] */
    public const DEMO_STAFF = [
        'Kerry' => ['manager', '1234'],
        'James' => ['server', '2345'],
        'Eugene' => ['server', '3456'],
        'Lily' => ['server', '4567'],
    ];

    public function run(): void
    {
        if (Staff::query()->exists()) {
            $this->command?->info('staff table already has rows — skipping staff seed.');

            return;
        }

        foreach (self::DEMO_STAFF as $name => [$role, $pin]) {
            Staff::create([
                'name' => $name,
                'role' => $role,
                'pin_hash' => Hash::make($pin),
            ]);
            $this->command?->info("Created {$name} ({$role}) — demo PIN {$pin}");
        }
    }
}
