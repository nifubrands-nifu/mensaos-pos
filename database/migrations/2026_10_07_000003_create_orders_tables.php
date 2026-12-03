<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An order is either a table order (table_id set) or a tab / take-out
        // (tab_name set, table_id NULL) — tabs work exactly like tables, they
        // just don't exist until created and are named rather than numbered.
        // MySQL DDL is not transactional, so a migration that dies half-way leaves
        // its tables behind. Every table below is guarded so a re-run completes
        // the job instead of failing with "Table already exists".
        if (! Schema::hasTable('orders')) {
            $this->createOrders();
        }

        if (! Schema::hasTable('order_items')) {
            $this->createOrderItems();
        }
    }

    private function createOrders(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->increments('id');
            $table->enum('order_type', ['table', 'tab', 'quick_service', 'take_out']);
            $table->unsignedInteger('table_id')->nullable();
            $table->string('tab_name', 60)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->unsignedInteger('waiter_id');
            $table->integer('guest_count')->default(1);
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('surcharge_pct', 5, 2)->default(0);
            $table->dateTime('opened_at')->useCurrent();
            $table->dateTime('closed_at')->nullable();

            // No ON DELETE SET NULL here: MySQL 8 refuses a CHECK constraint on a column
            // that has a SET NULL/CASCADE foreign-key action (error 3823), and nulling
            // table_id would break the table-or-tab rule anyway. A table that still
            // has orders therefore cannot be deleted.
            $table->foreign('table_id')->references('id')->on('restaurant_tables');
            $table->foreign('waiter_id')->references('id')->on('staff');

            $table->index('status', 'idx_orders_status');
            $table->index('waiter_id', 'idx_orders_waiter');
            $table->index('table_id', 'idx_orders_table');
        });

        // SQLite can't add CHECK constraints after table creation, so this
        // guard only applies on MySQL/MariaDB/PostgreSQL (the production targets).
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            try {
                DB::statement("ALTER TABLE orders ADD CONSTRAINT chk_order_target CHECK (
                    (order_type = 'table' AND table_id IS NOT NULL AND tab_name IS NULL) OR
                    (order_type = 'tab'   AND table_id IS NULL AND tab_name IS NOT NULL) OR
                    (order_type IN ('quick_service','take_out') AND table_id IS NULL)
                )");
            } catch (\Throwable $e) {
                // Defence in depth only: the controllers already enforce this shape.
                // Never let an engine that rejects the CHECK block the whole schema.
                Log::warning('orders CHECK constraint not applied: '.$e->getMessage());
            }
        }
    }

    private function createOrderItems(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->string('name', 120);
            $table->string('course', 40)->nullable();
            $table->integer('guest_number')->default(1);
            $table->integer('qty')->default(1);
            $table->decimal('unit_price', 8, 2)->default(0);
            $table->boolean('is_modifier')->default(false);
            $table->enum('status', ['queued', 'cooking', 'served'])->default('queued');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->index('order_id', 'idx_items_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
