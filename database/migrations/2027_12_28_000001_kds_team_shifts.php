<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kitchen team and kitchen shifts: staff carry the HR department the Back Office sent; a KDS code has a role; a shift is started and ended with a code. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $t) {
            Schema::hasColumn('staff', 'department_code') || $t->string('department_code', 8)->nullable();
            Schema::hasColumn('staff', 'department_name') || $t->string('department_name', 80)->nullable();
        });
        Schema::table('kds_codes', function (Blueprint $t) {
            Schema::hasColumn('kds_codes', 'role') || $t->string('role', 10)->default('chef');        // chef | head
            Schema::hasColumn('kds_codes', 'assigned_by') || $t->unsignedBigInteger('assigned_by')->nullable();
        });
        Schema::hasTable('kds_shifts') || Schema::create('kds_shifts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('started_by');
            $t->dateTime('started_at');
            $t->unsignedBigInteger('ended_by')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->string('screen', 60)->nullable();
            $t->string('note', 200)->nullable();
            $t->timestamps();
            $t->index('ended_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kds_shifts');
    }
};
