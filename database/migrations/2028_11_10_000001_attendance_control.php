<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Attendance control: accepting hours, manual attendances, voiding, schedules, and the rights that guard them (defined in the Back Office). */
return new class extends Migration
{
    private const PERMS = [
        'ATTENDANCE_VIEW' => 'Attendance control: view who is clocked in and the day attendance',
        'ATTENDANCE_EDIT' => 'Attendance control: accept hours, edit or delete an attendance',
        'ATTENDANCE_FORCE' => 'Attendance control: force a clock-out and add an attendance by hand',
        'ATTENDANCE_REPORT' => 'Attendance control: run and print the attendance report',
    ];

    public function up(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $t) {
            foreach ([
                'accepted_in_at' => fn () => $t->dateTime('accepted_in_at')->nullable(),
                'accepted_out_at' => fn () => $t->dateTime('accepted_out_at')->nullable(),
                'accept_rule' => fn () => $t->string('accept_rule', 10)->nullable(),          // schedule | time | none
                'accepted_minutes' => fn () => $t->unsignedInteger('accepted_minutes')->nullable(),
                'accepted_by_staff_id' => fn () => $t->unsignedInteger('accepted_by_staff_id')->nullable(),
                'accepted_at' => fn () => $t->dateTime('accepted_at')->nullable(),
                'is_manual' => fn () => $t->boolean('is_manual')->default(false),
                'note' => fn () => $t->string('note', 255)->nullable(),
                'voided_at' => fn () => $t->dateTime('voided_at')->nullable(),
            ] as $col => $add) {
                Schema::hasColumn('attendance_sessions', $col) || $add();
            }
        });
        Schema::hasTable('attendance_schedules') || Schema::create('attendance_schedules', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('staff_id')->index();
            $t->date('work_date')->index();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->string('source', 20)->default('manual');      // manual | back_office
            $t->timestamps();
        });
        if (Schema::hasTable('permissions')) {
            foreach (self::PERMS as $code => $label) {
                DB::table('permissions')->updateOrInsert(['code' => $code], ['label' => $label]);
            }
            if (Schema::hasTable('staff_permissions') && Schema::hasTable('staff')) {
                foreach (DB::table('staff')->where('role', 'manager')->pluck('id') as $id) {
                    foreach (array_keys(self::PERMS) as $code) {
                        DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => $code], []);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_schedules');
        Schema::table('attendance_sessions', function (Blueprint $t) {
            $cols = array_values(array_filter(['accepted_in_at', 'accepted_out_at', 'accept_rule', 'accepted_minutes', 'accepted_by_staff_id', 'accepted_at', 'is_manual', 'note', 'voided_at'], fn ($c) => Schema::hasColumn('attendance_sessions', $c)));
            $cols && $t->dropColumn($cols);
        });
        Schema::hasTable('staff_permissions') && DB::table('staff_permissions')->whereIn('permission_code', array_keys(self::PERMS))->delete();
        Schema::hasTable('permissions') && DB::table('permissions')->whereIn('code', array_keys(self::PERMS))->delete();
    }
};
