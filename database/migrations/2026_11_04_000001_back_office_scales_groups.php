<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('size_scales', function (Blueprint $t) {
            $t->string('external_code', 80)->nullable()->unique();   // set when the back office owns the scale
        });
        Schema::table('modifier_groups', function (Blueprint $t) {
            $t->string('external_code', 80)->nullable()->unique();   // set when the back office owns the group
        });
    }

    public function down(): void
    {
        Schema::table('modifier_groups', fn (Blueprint $t) => $t->dropColumn('external_code'));
        Schema::table('size_scales', fn (Blueprint $t) => $t->dropColumn('external_code'));
    }
};
