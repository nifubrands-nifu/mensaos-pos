<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The loyalty guest identified on an order and the offers applied to it. Points and rules live in the Back Office. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('order_loyalty') || Schema::create('order_loyalty', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id')->unique();
            $t->string('guest_ref', 60);
            $t->string('guest_name', 80)->nullable();
            $t->unsignedInteger('points')->default(0);
            $t->string('tier', 60)->nullable();
            $t->json('applied')->nullable();   // [{campaign_id, version, name, discount_cents, bonus_points}]
            $t->json('notes')->nullable();     // gifts and messages for the cashier
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_loyalty');
    }
};
