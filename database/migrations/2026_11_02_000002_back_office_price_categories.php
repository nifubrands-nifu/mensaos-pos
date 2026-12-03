<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_categories', function (Blueprint $t) {
            $t->string('external_code', 80)->nullable()->unique();   // set when the back office owns the category
        });
    }

    public function down(): void
    {
        Schema::table('price_categories', fn (Blueprint $t) => $t->dropColumn('external_code'));
    }
};
