<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Closing a till is a blind count with up to three tries; every try is kept, and the result (exact, short, over) is stored on the shift. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('till_shift_counts') || Schema::create('till_shift_counts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shift_id')->index();
            $t->unsignedTinyInteger('attempt');
            $t->decimal('amount', 10, 2);                            // what the cashier entered
            $t->unsignedBigInteger('staff_id');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['shift_id', 'attempt']);
        });
        if (Schema::hasTable('till_shifts') && ! Schema::hasColumn('till_shifts', 'count_result')) {
            Schema::table('till_shifts', function (Blueprint $t) {
                $t->string('count_result', 8)->nullable();             // exact | short | over, set when the shift closes
                $t->unsignedTinyInteger('count_attempts')->default(0);
                $t->unsignedBigInteger('variance_entry_id')->nullable();   // the house account entry a shortage or surplus was posted as
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('till_shift_counts');
        if (Schema::hasColumn('till_shifts', 'count_result')) {
            Schema::table('till_shifts', fn (Blueprint $t) => $t->dropColumn(['count_result', 'count_attempts', 'variance_entry_id']));
        }
    }
};
