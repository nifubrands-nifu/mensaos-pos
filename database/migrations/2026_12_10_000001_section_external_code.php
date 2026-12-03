<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('sections', 'external_code') || Schema::table('sections', function (Blueprint $t) {
            $t->string('external_code', 40)->nullable()->unique();   // the back office's code for a section it sends
        });
    }

    public function down(): void
    {
        Schema::hasColumn('sections', 'external_code') && Schema::table('sections', function (Blueprint $t) {
            $t->dropUnique(['external_code']);
            $t->dropColumn('external_code');
        });
    }
};
