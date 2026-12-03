<?php

namespace Database\Seeders;

use App\Models\AttendanceEvent;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use Illuminate\Database\Seeder;

/**
 * Clocks the demo staff in so the POS gate lets them straight through.
 * To see the gate working, clock one out on attendance.html and try to sign in.
 * Idempotent: anyone already clocked in is left alone.
 */
class AttendanceSeeder extends Seeder
{
    public function run(AttendanceService $attendance): void
    {
        foreach (Staff::where('is_active', true)->get() as $staff) {
            $attendance->record($staff->id, AttendanceEvent::CLOCK_IN, 'SEED');
        }
    }
}
