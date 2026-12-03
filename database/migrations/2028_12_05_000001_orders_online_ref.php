<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The Back Office's number for an order a guest placed on a website: one order per number, however often the till asks.
        Schema::table('orders', function (Blueprint $t) {
            $t->string('online_ref', 30)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropUnique(['online_ref']);
            $t->dropColumn('online_ref');
        });
    }
};
