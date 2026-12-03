<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A payment can be taken against one guest bill of a split table, so each guest's share shows as paid. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'guest_bill_id')) {
            Schema::table('payments', fn (Blueprint $t) => $t->unsignedBigInteger('guest_bill_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payments', 'guest_bill_id')) {
            Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('guest_bill_id'));
        }
    }
};
