<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What this till remembers about guest wallets so it can still take a wallet payment with no connection, and the e-receipt details typed on an order. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('wallet_cache') || Schema::create('wallet_cache', function (Blueprint $t) {
            $t->id();
            $t->string('guest_ref', 60);
            $t->string('program', 30);
            $t->string('name', 80)->nullable();
            $t->string('currency', 8)->nullable();
            $t->bigInteger('balance_cents')->default(0);
            $t->string('mode', 12)->default('none');            // none | cached | fixed | unlimited
            $t->unsignedBigInteger('max_cents')->nullable();    // the fixed overdraft
            $t->unsignedInteger('grace_hours')->default(0);
            $t->text('secret')->nullable();                     // encrypted
            $t->timestamp('cached_at')->nullable();
            $t->bigInteger('offline_spent_cents')->default(0);
            $t->unsignedBigInteger('last_window')->default(0);
            $t->unsignedBigInteger('last_order_id')->nullable();
            $t->timestamps();
            $t->unique(['guest_ref', 'program']);
        });
        Schema::table('order_loyalty', function (Blueprint $t) {
            Schema::hasColumn('order_loyalty', 'combos') || $t->json('combos')->nullable();
            Schema::hasColumn('order_loyalty', 'receipt_phone') || $t->string('receipt_phone', 20)->nullable();
            Schema::hasColumn('order_loyalty', 'receipt_channel') || $t->string('receipt_channel', 12)->nullable();
        });
        Schema::table('order_loyalty', fn (Blueprint $t) => $t->string('guest_ref', 60)->nullable()->change());
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_cache');
        Schema::table('order_loyalty', fn (Blueprint $t) => $t->dropColumn(['combos', 'receipt_phone', 'receipt_channel']));
    }
};
