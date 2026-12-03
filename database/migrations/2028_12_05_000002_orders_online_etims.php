<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whether the website an order came from wants a KRA eTIMS receipt for it (null: not an online order).
        Schema::table('orders', fn (Blueprint $t) => $t->boolean('online_etims')->nullable());
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('online_etims'));
    }
};
