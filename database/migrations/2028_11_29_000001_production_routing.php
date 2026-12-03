<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Production places drive KOT printing and kitchen-display stations; printers are linked to places, with duplicate and backup printers. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('production_places', 'kds_station')) {
            Schema::table('production_places', fn (Blueprint $t) => $t->boolean('kds_station')->default(false));   // shown as its own station on the kitchen display
        }
        Schema::hasTable('printer_routes') || Schema::create('printer_routes', function (Blueprint $t) {
            $t->id();
            $t->string('target', 60)->index();          // place:{id} | kitchen (items with no production place) | receipt
            $t->unsignedBigInteger('device_id')->index();
            $t->string('mode', 12);                     // primary | duplicate | backup
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printer_routes');
        Schema::hasColumn('production_places', 'kds_station') && Schema::table('production_places', fn (Blueprint $t) => $t->dropColumn('kds_station'));
    }
};
