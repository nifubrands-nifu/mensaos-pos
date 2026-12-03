<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A device has the same code here and in the Back Office, and may belong to one till only (a printer plugged into it). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $t) {
            Schema::hasColumn('devices', 'external_code') || $t->string('external_code', 40)->nullable()->unique();
            Schema::hasColumn('devices', 'terminal_code') || $t->string('terminal_code', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $t) {
            Schema::hasColumn('devices', 'external_code') && $t->dropColumn('external_code');
            Schema::hasColumn('devices', 'terminal_code') && $t->dropColumn('terminal_code');
        });
    }
};
