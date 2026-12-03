<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_lists', function (Blueprint $t) {
            $t->string('external_code', 80)->nullable()->unique();   // set when the back office owns the list
            $t->timestamp('effective_from')->nullable();
            $t->timestamp('effective_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('price_lists', fn (Blueprint $t) => $t->dropColumn(['external_code', 'effective_from', 'effective_to']));
    }
};
