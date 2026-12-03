<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A weighed item can list portion weights in grams (100, 300, 500): one tap sells that exact weight, no scale or keyed weight needed. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('items', 'weight_portions')) {
            Schema::table('items', fn (Blueprint $t) => $t->json('weight_portions')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('items', 'weight_portions')) {
            Schema::table('items', fn (Blueprint $t) => $t->dropColumn('weight_portions'));
        }
    }
};
