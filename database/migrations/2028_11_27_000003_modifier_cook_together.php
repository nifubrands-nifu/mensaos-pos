<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modifier_groups', function (Blueprint $t) {
            Schema::hasColumn('modifier_groups', 'cook_together') || $t->boolean('cook_together')->default(true);   // prepared with the main item; off = its own line on the kitchen ticket
            Schema::hasColumn('modifier_groups', 'cooking_type') || $t->string('cooking_type', 30)->nullable();      // Kitchen, Bar, Baking…
        });
    }

    public function down(): void
    {
        Schema::table('modifier_groups', fn (Blueprint $t) => $t->dropColumn(['cook_together', 'cooking_type']));
    }
};
