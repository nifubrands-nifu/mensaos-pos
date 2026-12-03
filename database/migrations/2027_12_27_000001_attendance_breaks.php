<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Breaks taken inside a work session (meal or rest). The clock events stay as they are; a break only subtracts from paid time. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('attendance_breaks') || Schema::create('attendance_breaks', function (Blueprint $t) {
            $t->increments('id');
            $t->uuid('uuid')->unique();
            $t->unsignedInteger('session_id');
            $t->unsignedInteger('staff_id');
            $t->string('kind', 10)->default('meal');          // meal | rest
            $t->dateTime('started_at');
            $t->dateTime('ended_at')->nullable();
            $t->string('source', 20)->default('PIN');
            $t->timestamps();
            $t->foreign('session_id')->references('id')->on('attendance_sessions')->cascadeOnDelete();
            $t->index(['staff_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_breaks');
    }
};
