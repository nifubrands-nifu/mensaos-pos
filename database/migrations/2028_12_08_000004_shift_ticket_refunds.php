<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A ticket order refunded in the Back Office drops out of the shift's totals.
        Schema::hasColumn('shift_ticket_sales', 'refunded_at') || Schema::table('shift_ticket_sales', function (Blueprint $t) {
            $t->timestamp('refunded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::hasColumn('shift_ticket_sales', 'refunded_at') && Schema::table('shift_ticket_sales', function (Blueprint $t) {
            $t->dropColumn('refunded_at');
        });
    }
};
