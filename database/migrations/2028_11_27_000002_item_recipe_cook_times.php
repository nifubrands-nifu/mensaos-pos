<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $t) {
            Schema::hasColumn('items', 'recipe_cook_sec') || $t->unsignedInteger('recipe_cook_sec')->nullable();        // from the recipe's technology card
            Schema::hasColumn('items', 'recipe_cook_peak_sec') || $t->unsignedInteger('recipe_cook_peak_sec')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['recipe_cook_sec', 'recipe_cook_peak_sec']));
    }
};
