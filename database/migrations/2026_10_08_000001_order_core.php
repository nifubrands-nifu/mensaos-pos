<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: persistent orders. Additive except for widening columns:
 * statuses become strings (more states), qty becomes a decimal (weighed items).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Changing column types rebuilds the table on SQLite; keep foreign keys out of the way meanwhile.
        Schema::disableForeignKeyConstraints();
        try {
            $this->migrate();
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function migrate(): void
    {
        // ---- orders -------------------------------------------------------
        if (! Schema::hasColumn('orders', 'revision')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('status', 20)->default('open')->change();   // open, held, printed, guest_bill_printed, closed, cancelled
            });

            Schema::table('orders', function (Blueprint $table) {
                $table->unsignedInteger('revision')->default(1);           // bumped by every change; stale writers get a conflict
                $table->boolean('top_priority')->default(false);
                $table->unsignedInteger('active_table_id')->nullable();    // = table_id while the order is live; UNIQUE => one live order per table
                $table->dateTime('held_at')->nullable();
                $table->string('close_reason', 255)->nullable();
                $table->unsignedInteger('closed_by_staff_id')->nullable();
                $table->unique('active_table_id', 'uq_orders_active_table');
                $table->foreign('closed_by_staff_id')->references('id')->on('staff');
            });

            // Existing live table orders claim their table.
            DB::table('orders')->where('order_type', 'table')->whereIn('status', ['open', 'held'])
                ->update(['active_table_id' => DB::raw('table_id')]);
        }

        // ---- order_tables: an order can span tables (merge, later phases) -------
        Schema::hasTable('order_tables') || Schema::create('order_tables', function (Blueprint $table) {
            $table->unsignedInteger('order_id');
            $table->unsignedInteger('table_id');
            $table->boolean('is_primary')->default(true);

            $table->primary(['order_id', 'table_id']);
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('table_id')->references('id')->on('restaurant_tables');
        });
        DB::table('orders')->whereNotNull('table_id')->orderBy('id')->each(function ($o) {
            DB::table('order_tables')->insertOrIgnore(['order_id' => $o->id, 'table_id' => $o->table_id, 'is_primary' => true]);
        });

        // ---- order_items --------------------------------------------------
        if (! Schema::hasColumn('order_items', 'item_id')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->string('status', 20)->default('new')->change();    // new, queued, cooking, served
                $table->decimal('qty', 10, 3)->default(1)->change();
                $table->decimal('unit_price', 10, 2)->default(0)->change();
            });

            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedInteger('item_id')->nullable();            // null for comment lines and legacy rows
                $table->unsignedInteger('parent_id')->nullable();          // modifier rows point at their line
                $table->unsignedInteger('price_list_id')->nullable();      // snapshot of the list the price came from
                $table->string('size_name', 40)->nullable();
                $table->boolean('is_comment')->default(false);
                $table->string('client_key', 64)->nullable();              // idempotency: one line per key per order
                $table->dateTime('sent_at')->nullable();                   // fired to the kitchen; starts the cook timer
                $table->dateTime('deleted_at')->nullable();
                $table->unsignedInteger('created_by_staff_id')->nullable();

                $table->foreign('item_id')->references('id')->on('items');
                $table->foreign('parent_id')->references('id')->on('order_items')->cascadeOnDelete();
                $table->foreign('created_by_staff_id')->references('id')->on('staff');
                $table->unique(['order_id', 'client_key'], 'uq_items_order_client_key');
            });
        }

        // Legacy rows were all already "ordered", not drafts.
        DB::table('order_items')->where('status', 'queued')->whereNull('sent_at')->update(['sent_at' => DB::raw('created_at')]);

        // ---- guests: real rows (backfill from guest_count) ---------------------
        DB::table('orders')->orderBy('id')->each(function ($o) {
            if (DB::table('order_guests')->where('order_id', $o->id)->exists()) {
                return;
            }
            for ($n = 1; $n <= max(1, (int) $o->guest_count); $n++) {
                DB::table('order_guests')->insert(['order_id' => $o->id, 'sequence_no' => $n]);
            }
        });

        // ---- per-section problem thresholds -----------------------------------
        if (! Schema::hasColumn('sections', 'flag_minutes')) {
            Schema::table('sections', function (Blueprint $table) {
                $table->unsignedSmallInteger('flag_minutes')->nullable();     // null = use config/pos.php
                $table->unsignedSmallInteger('urgent_minutes')->nullable();
            });
        }

        // ---- print jobs ------------------------------------------------------
        Schema::hasTable('print_jobs') || Schema::create('print_jobs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->string('kind', 20);                                 // kitchen
            $table->string('status', 20)->default('pending');           // pending until a device confirms; failed; printed
            $table->json('payload');
            $table->unsignedInteger('created_by_staff_id')->nullable();
            $table->dateTime('printed_at')->nullable();
            $table->timestamps();

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('created_by_staff_id')->references('id')->on('staff');
            $table->index(['status', 'kind']);
        });

        // ---- idempotency keys ------------------------------------------------
        Schema::hasTable('idempotency_keys') || Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('staff_id');
            $table->string('key', 64);
            $table->string('fingerprint', 64);
            $table->unsignedSmallInteger('status_code')->nullable();    // null while the first request is still running
            $table->longText('response')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->unique(['staff_id', 'key'], 'uq_idem_staff_key');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('order_tables');
    }
};
