<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The production place that makes one option, whatever its group says (set from the Back Office option line "Name | price | default | PLACE").
        Schema::table('modifier_options', function (Blueprint $t) {
            $t->foreignId('production_place_id')->nullable()->constrained('production_places')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('modifier_options', function (Blueprint $t) {
            $t->dropConstrainedForeignId('production_place_id');
        });
    }
};
