<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where an item is made (Kitchen, Bar, Pastry…), so reports can group sales by production place. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('production_places') || Schema::create('production_places', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('external_code', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        if (! Schema::hasColumn('items', 'production_place_id')) {
            Schema::table('items', fn (Blueprint $t) => $t->unsignedBigInteger('production_place_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('items', 'production_place_id')) {
            Schema::table('items', fn (Blueprint $t) => $t->dropColumn('production_place_id'));
        }
        Schema::dropIfExists('production_places');
    }
};
