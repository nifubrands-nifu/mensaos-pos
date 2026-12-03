<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Username and password sign-in for the default Admin (and any Back Office user flagged for it); such people are not tied to attendance clock-in. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $t) {
            $t->string('username', 60)->nullable()->unique();
            $t->string('password_hash')->nullable();
            $t->boolean('attendance_exempt')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $t) {
            $t->dropColumn(['username', 'password_hash', 'attendance_exempt']);
        });
    }
};
