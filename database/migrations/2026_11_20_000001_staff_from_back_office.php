<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->string('external_code', 20)->nullable()->unique();   // the Back Office employee number; blank = a person made on this POS
            $table->dateTime('synced_at')->nullable();                   // when the Back Office last confirmed this person
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropUnique(['external_code']);
            $table->dropColumn(['external_code', 'synced_at']);
        });
    }
};
