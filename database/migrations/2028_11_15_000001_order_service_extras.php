<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Closed-order search by the number a third party gave it, banquet start and reminders, and the guest's consent to data processing. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('orders', 'external_number') || Schema::table('orders', fn (Blueprint $t) => $t->string('external_number', 60)->nullable()->index());
        Schema::table('customers', function (Blueprint $t) {
            Schema::hasColumn('customers', 'data_consent') || $t->boolean('data_consent')->nullable();           // null = not asked yet
            Schema::hasColumn('customers', 'data_consent_at') || $t->dateTime('data_consent_at')->nullable();
            Schema::hasColumn('customers', 'notify_order_status') || $t->boolean('notify_order_status')->default(false);
        });
        Schema::table('reservations', function (Blueprint $t) {
            Schema::hasColumn('reservations', 'started_at') || $t->dateTime('started_at')->nullable();
            Schema::hasColumn('reservations', 'remind') || $t->boolean('remind')->default(true);
        });
    }

    public function down(): void
    {
        Schema::hasColumn('orders', 'external_number') && Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('external_number'));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(array_values(array_filter(['data_consent', 'data_consent_at', 'notify_order_status'], fn ($c) => Schema::hasColumn('customers', $c)))));
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn(array_values(array_filter(['started_at', 'remind'], fn ($c) => Schema::hasColumn('reservations', $c)))));
    }
};
