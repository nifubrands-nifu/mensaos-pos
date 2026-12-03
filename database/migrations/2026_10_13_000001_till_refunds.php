<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8b: till shifts, cash movements, refunds. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('till_shifts')) {
            Schema::create('till_shifts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cashier_id')->index();
                $table->string('status', 10)->default('open')->index();      // open | closed
                $table->decimal('opening_float', 10, 2)->default(0);
                $table->timestamp('opened_at')->useCurrent();
                $table->timestamp('closed_at')->nullable();
                $table->decimal('expected_cash', 10, 2)->nullable();          // frozen when the shift closes
                $table->decimal('counted_cash', 10, 2)->nullable();
                $table->decimal('variance', 10, 2)->nullable();               // counted - expected
                $table->unsignedBigInteger('closed_by_id')->nullable();
                $table->unsignedBigInteger('handed_to_id')->nullable();
                $table->string('note', 250)->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('cash_movements')) {
            Schema::create('cash_movements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shift_id')->index();
                $table->string('type', 12);                                    // deposit | withdrawal | no_sale
                $table->decimal('amount', 10, 2)->default(0);
                $table->string('reason', 250)->nullable();
                $table->unsignedBigInteger('staff_id');
                $table->unsignedBigInteger('authorized_by_id')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
        if (! Schema::hasTable('refunds')) {
            Schema::create('refunds', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('payment_id')->index();
                $table->unsignedBigInteger('order_id')->index();
                $table->string('plugin_id', 60);
                $table->string('method', 30);
                $table->decimal('amount', 10, 2);
                $table->string('reason', 250);
                $table->string('status', 12)->default('succeeded');            // succeeded | failed
                $table->boolean('manual')->default(false);                      // paid back outside the POS
                $table->string('reference', 120)->nullable();
                $table->string('message', 250)->nullable();
                $table->unsignedBigInteger('staff_id');
                $table->unsignedBigInteger('authorized_by_id')->nullable();
                $table->unsignedBigInteger('shift_id')->nullable()->index();
                $table->string('idempotency_key', 80)->nullable()->unique();
                $table->timestamps();
            });
        }
        if (Schema::hasTable('payments') && ! Schema::hasColumn('payments', 'shift_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->unsignedBigInteger('shift_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('till_shifts');
        if (Schema::hasColumn('payments', 'shift_id')) {
            Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('shift_id'));
        }
    }
};
