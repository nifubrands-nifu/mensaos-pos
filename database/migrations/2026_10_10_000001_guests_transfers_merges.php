<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: guest bills, configured deletion reasons, delete metadata on the
 * (soft-deleted) line, grouped tables with one-live-order-per-table, merge/split links.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            $this->migrate();
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function migrate(): void
    {
        Schema::hasTable('guest_bills') || Schema::create('guest_bills', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->json('guest_numbers');
            $table->decimal('subtotal', 10, 2);
            $table->decimal('discount', 10, 2)->default(0);
            $table->decimal('surcharge', 10, 2)->default(0);
            $table->decimal('tax', 10, 2)->default(0);
            $table->decimal('total', 10, 2);
            $table->string('status', 10)->default('active');           // active | voided
            $table->unsignedInteger('printed_by_staff_id')->nullable();
            $table->dateTime('printed_at')->useCurrent();
            $table->unsignedInteger('voided_by_staff_id')->nullable();
            $table->unsignedInteger('void_authorized_by_staff_id')->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->index(['order_id', 'status']);
        });

        Schema::hasTable('deletion_reasons') || Schema::create('deletion_reasons', function (Blueprint $table) {
            $table->string('code', 40)->primary();
            $table->string('name', 80);
            $table->boolean('requires_comment')->default(false);
            $table->boolean('writes_off_stock')->default(false);      // a sent item deleted for this reason is waste, not returned to stock
            $table->boolean('allow_house')->default(true);            // who may bear the cost
            $table->boolean('allow_waiter')->default(false);
            $table->boolean('allow_employee')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
        });
        $reasons = [
            ['mistake', 'Entered by mistake', false, false, true, false, false],
            ['guest_changed_mind', 'Guest changed their mind', false, true, true, false, false],
            ['spoiled', 'Spoiled or dropped', false, true, true, true, true],
            ['quality', 'Quality complaint', true, true, true, true, true],
            ['other', 'Other', true, false, true, true, true],
        ];
        foreach ($reasons as $i => [$code, $name, $comment, $writeOff, $house, $waiter, $employee]) {
            DB::table('deletion_reasons')->insertOrIgnore([
                'code' => $code, 'name' => $name, 'requires_comment' => $comment, 'writes_off_stock' => $writeOff,
                'allow_house' => $house, 'allow_waiter' => $waiter, 'allow_employee' => $employee, 'position' => $i,
            ]);
        }

        if (! Schema::hasColumn('order_items', 'delete_reason_code')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedInteger('deleted_by_staff_id')->nullable();
                $table->string('delete_reason_code', 40)->nullable();
                $table->string('delete_comment', 255)->nullable();
                $table->string('write_off_type', 10)->nullable();           // house | waiter | employee
                $table->unsignedInteger('cost_bearer_staff_id')->nullable();
                $table->unsignedInteger('delete_authorized_by_staff_id')->nullable();
            });
        }

        if (! Schema::hasColumn('orders', 'merged_into_order_id')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->unsignedInteger('merged_into_order_id')->nullable();
                $table->unsignedInteger('split_from_order_id')->nullable();
            });
        }

        // One live order per table, including every member of a grouped-table order.
        if (! Schema::hasColumn('order_tables', 'active_key')) {
            Schema::table('order_tables', function (Blueprint $table) {
                $table->unsignedInteger('active_key')->nullable();         // = table_id while the order is live
                $table->unique('active_key', 'uq_order_tables_active');
            });
            DB::table('order_tables')->join('orders', 'orders.id', '=', 'order_tables.order_id')
                ->whereIn('orders.status', ['open', 'held', 'printed', 'guest_bill_printed'])
                ->update(['order_tables.active_key' => DB::raw('order_tables.table_id')]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('deletion_reasons');
        Schema::dropIfExists('guest_bills');
    }
};
