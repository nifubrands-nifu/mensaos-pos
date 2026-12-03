<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A modifier group is made with the main item, or at a production place of its own (set in the Back Office). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('modifier_groups', 'production_place_id') || Schema::table('modifier_groups', fn (Blueprint $t) => $t->unsignedBigInteger('production_place_id')->nullable());
    }

    public function down(): void
    {
        Schema::hasColumn('modifier_groups', 'production_place_id') && Schema::table('modifier_groups', fn (Blueprint $t) => $t->dropColumn('production_place_id'));
    }
};
