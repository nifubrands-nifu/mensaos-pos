<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            Schema::hasColumn('reservations', 'deposit_status') || $t->string('deposit_status', 12)->nullable();     // Back Office's word: due, paid, refund_due, ...
            Schema::hasColumn('reservations', 'deposit_asked') || $t->decimal('deposit_asked', 10, 2)->nullable();
            Schema::hasColumn('reservations', 'deposit_due_at') || $t->dateTime('deposit_due_at')->nullable();
        });
        // A deposit the Back Office recorded has no till employee behind it.
        Schema::table('reservation_payments', fn (Blueprint $t) => $t->unsignedInteger('staff_id')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->dropColumn(array_values(array_filter(['deposit_status', 'deposit_asked', 'deposit_due_at'], fn ($c) => Schema::hasColumn('reservations', $c))));
        });
        // staff_id stays nullable: rows without a staff member may exist.
    }
};
