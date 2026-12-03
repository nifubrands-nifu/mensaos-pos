<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance subsystem (Architecture Guide v2 §4, §10):
 *   attendance_events       immutable CLOCK_IN / CLOCK_OUT source events
 *   attendance_sessions     one row per work session (open until clocked out)
 *   attendance_adjustments  manager corrections that keep the original evidence
 */
return new class extends Migration
{
    public function up(): void
    {
        // hasTable() guards: MySQL DDL isn't transactional, so after a half-failed run
        // the next `migrate` finishes the remaining tables instead of erroring.
        Schema::hasTable('attendance_sessions') || Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('staff_id');
            $table->dateTime('clock_in_at');
            $table->dateTime('clock_out_at')->nullable();
            $table->string('clock_in_source', 20)->default('PIN');
            $table->string('clock_out_source', 20)->nullable();
            // Equals staff_id while the session is open and NULL once closed. The
            // unique index therefore makes a second open session for the same
            // employee impossible even under concurrent requests.
            $table->unsignedInteger('active_staff_id')->nullable()->unique();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('staff_id')->references('id')->on('staff');
            $table->index(['staff_id', 'clock_in_at'], 'idx_att_sessions_staff_in');
        });

        Schema::hasTable('attendance_events') || Schema::create('attendance_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('staff_id');
            $table->unsignedInteger('session_id')->nullable();
            $table->enum('event', ['CLOCK_IN', 'CLOCK_OUT']);
            $table->dateTime('occurred_at');
            $table->string('source', 20)->default('PIN'); // PIN | BIOMETRIC | ZKTECO | ...
            $table->json('meta')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('staff_id')->references('id')->on('staff');
            $table->foreign('session_id')->references('id')->on('attendance_sessions')->nullOnDelete();
            $table->index(['staff_id', 'occurred_at'], 'idx_att_events_staff_time');
        });

        Schema::hasTable('attendance_adjustments') || Schema::create('attendance_adjustments', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('session_id');
            $table->unsignedInteger('adjusted_by_staff_id');
            $table->string('field', 30);              // clock_in_at | clock_out_at
            $table->dateTime('original_value')->nullable();
            $table->dateTime('new_value')->nullable();
            $table->string('reason', 255);
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('session_id')->references('id')->on('attendance_sessions')->cascadeOnDelete();
            $table->foreign('adjusted_by_staff_id')->references('id')->on('staff');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_adjustments');
        Schema::dropIfExists('attendance_events');
        Schema::dropIfExists('attendance_sessions');
    }
};
