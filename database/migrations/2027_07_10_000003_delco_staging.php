<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Delco staging: a promised time for delivery and collection orders, and when a collection order was handed over. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            Schema::hasColumn('orders', 'promised_at') || $t->timestamp('promised_at')->nullable();
            Schema::hasColumn('orders', 'collected_at') || $t->timestamp('collected_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            Schema::hasColumn('orders', 'promised_at') && $t->dropColumn('promised_at');
            Schema::hasColumn('orders', 'collected_at') && $t->dropColumn('collected_at');
        });
    }
};
