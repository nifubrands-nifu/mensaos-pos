<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many times one coupon number may be taken as a payment (null = no limit).
        Schema::hasColumn('coupons', 'max_uses') || Schema::table('coupons', function (Blueprint $t) {
            $t->unsignedInteger('max_uses')->nullable();
        });
    }

    public function down(): void
    {
        Schema::hasColumn('coupons', 'max_uses') && Schema::table('coupons', function (Blueprint $t) {
            $t->dropColumn('max_uses');
        });
    }
};
