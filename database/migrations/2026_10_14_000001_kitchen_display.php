<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9: the kitchen display reads item statuses and kitchen tickets (print jobs) from the order records. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_items', 'ticket_id')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedInteger('ticket_id')->nullable()->index();      // the kitchen print job that sent this line
                $table->timestamp('cooking_at')->nullable();
                $table->timestamp('served_at')->nullable();
            });
        }
        if (! Schema::hasColumn('print_jobs', 'bumped_at')) {
            Schema::table('print_jobs', function (Blueprint $table) {
                $table->timestamp('bumped_at')->nullable()->index();             // the kitchen is done with this ticket (or acknowledged a cancel)
                $table->unsignedInteger('bumped_by_staff_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn(['ticket_id', 'cooking_at', 'served_at']));
        Schema::table('print_jobs', fn (Blueprint $t) => $t->dropColumn(['bumped_at', 'bumped_by_staff_id']));
    }
};
