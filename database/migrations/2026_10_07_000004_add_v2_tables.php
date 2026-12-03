<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Port of database/migration_001_add_v2_tables.sql — permissions matrix
 * (Appendix A), audit log (Appendix B), order guests and discounts.
 * Additive: nothing here changes the orders / order_items columns the
 * API depends on.
 */
return new class extends Migration
{
    public function up(): void
    {
        // hasTable() guards: MySQL DDL isn't transactional, so after a half-failed run
        // the next `migrate` finishes the remaining tables instead of erroring.
        Schema::hasTable('permissions') || Schema::create('permissions', function (Blueprint $table) {
            $table->string('code', 20)->primary();
            $table->string('label', 120);
        });

        Schema::hasTable('staff_permissions') || Schema::create('staff_permissions', function (Blueprint $table) {
            $table->unsignedInteger('staff_id');
            $table->string('permission_code', 20);

            $table->primary(['staff_id', 'permission_code']);
            $table->foreign('staff_id')->references('id')->on('staff')->cascadeOnDelete();
            $table->foreign('permission_code')->references('code')->on('permissions')->cascadeOnDelete();
        });

        Schema::hasTable('audit_log') || Schema::create('audit_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('event_type', 60);
            $table->unsignedInteger('order_id')->nullable();
            $table->unsignedInteger('actor_staff_id')->nullable();
            $table->unsignedInteger('authorizing_staff_id')->nullable();
            $table->json('payload')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->foreign('actor_staff_id')->references('id')->on('staff');
            $table->foreign('authorizing_staff_id')->references('id')->on('staff');

            $table->index('order_id', 'idx_audit_order');
            $table->index('event_type', 'idx_audit_event_type');
        });

        Schema::hasTable('order_guests') || Schema::create('order_guests', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->integer('sequence_no');
            $table->string('display_name', 80)->nullable();
            $table->unsignedInteger('moved_from_order_id')->nullable();

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('moved_from_order_id')->references('id')->on('orders')->nullOnDelete();
            $table->unique(['order_id', 'sequence_no'], 'uq_order_guest_seq');
        });

        Schema::hasTable('discounts') || Schema::create('discounts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->unsignedInteger('order_item_id')->nullable();
            $table->enum('type', ['percent', 'fixed_amount', 'price_category', 'coupon', 'flyer', 'rounding']);
            $table->enum('source', ['card', 'name', 'manual', 'auto']);
            $table->decimal('value', 10, 2);
            $table->boolean('stackable')->default(false);
            $table->unsignedInteger('applied_by_staff_id')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('order_item_id')->references('id')->on('order_items')->cascadeOnDelete();
            $table->foreign('applied_by_staff_id')->references('id')->on('staff');
            $table->index('order_id', 'idx_discounts_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discounts');
        Schema::dropIfExists('order_guests');
        Schema::dropIfExists('audit_log');
        Schema::dropIfExists('staff_permissions');
        Schema::dropIfExists('permissions');
    }
};
