<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: one discount engine (rows in `discounts`), customers and their bindings, coupons, price
 * categories, discount presets, off-schedule selling and per-line price lists.
 * hasTable/hasColumn guards because MySQL DDL is not transactional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('price_categories') || Schema::create('price_categories', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->unsignedInteger('price_list_id');
            $table->boolean('is_active')->default(true);
        });

        Schema::hasTable('customers') || Schema::create('customers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 120);
            $table->string('phone', 30)->nullable()->index();
            $table->string('card_number', 40)->nullable()->unique();
            $table->decimal('discount_percent', 5, 2)->nullable();
            $table->unsignedInteger('price_category_id')->nullable();
            $table->boolean('stackable')->default(true);
            $table->boolean('allow_manual_entry')->default(true);   // false: the card must be swiped
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::hasTable('coupons') || Schema::create('coupons', function (Blueprint $table) {
            $table->increments('id');
            $table->string('number', 40)->unique();
            $table->string('name', 80);
            $table->string('mode', 20)->default('percent');          // percent | fixed_amount
            $table->decimal('value', 10, 2);
            $table->boolean('stackable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->dateTime('expires_at')->nullable();
        });

        Schema::hasTable('discount_presets') || Schema::create('discount_presets', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('type', 20)->default('percent');          // percent | fixed_amount
            $table->decimal('value', 10, 2)->nullable();             // null: keyed at the register
            $table->smallInteger('sign')->default(-1);               // -1 discount, +1 surcharge
            $table->boolean('stackable')->default(false);
            $table->boolean('discretionary')->default(false);        // may target one item
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
        });

        Schema::hasTable('order_customers') || Schema::create('order_customers', function (Blueprint $table) {
            $table->unsignedInteger('order_id');
            $table->unsignedInteger('customer_id');
            $table->primary(['order_id', 'customer_id']);
        });

        Schema::table('discounts', function (Blueprint $table) {
            Schema::hasColumn('discounts', 'sign') || $table->smallInteger('sign')->default(-1);
            Schema::hasColumn('discounts', 'label') || $table->string('label', 120)->nullable();
            Schema::hasColumn('discounts', 'kind') || $table->string('kind', 20)->default('manual');
            Schema::hasColumn('discounts', 'customer_id') || $table->unsignedInteger('customer_id')->nullable();
            Schema::hasColumn('discounts', 'price_category_id') || $table->unsignedInteger('price_category_id')->nullable();
            Schema::hasColumn('discounts', 'coupon_id') || $table->unsignedInteger('coupon_id')->nullable();
            Schema::hasColumn('discounts', 'preset_id') || $table->unsignedInteger('preset_id')->nullable();
            Schema::hasColumn('discounts', 'system') || $table->boolean('system')->default(false);
            Schema::hasColumn('discounts', 'detail') || $table->json('detail')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            Schema::hasColumn('orders', 'offschedule_price_list_id') || $table->unsignedInteger('offschedule_price_list_id')->nullable();
            Schema::hasColumn('orders', 'service_declined') || $table->boolean('service_declined')->default(false);
        });

        Schema::table('order_items', function (Blueprint $table) {
            Schema::hasColumn('order_items', 'original_unit_price') || $table->decimal('original_unit_price', 10, 2)->nullable();
            Schema::hasColumn('order_items', 'original_price_list_id') || $table->unsignedInteger('original_price_list_id')->nullable();
            Schema::hasColumn('order_items', 'price_list_override_id') || $table->unsignedInteger('price_list_override_id')->nullable();
        });

        // The two order-level percentages of earlier phases become ordinary rows.
        foreach (DB::table('orders')->where('discount_pct', '>', 0)->orWhere('surcharge_pct', '>', 0)->get(['id', 'discount_pct', 'surcharge_pct']) as $o) {
            foreach ([[-1, $o->discount_pct, 'Discount'], [1, $o->surcharge_pct, 'Surcharge']] as [$sign, $pct, $label]) {
                if ((float) $pct > 0) {
                    DB::table('discounts')->insert([
                        'order_id' => $o->id, 'type' => 'percent', 'source' => 'manual', 'value' => $pct, 'stackable' => 0,
                        'sign' => $sign, 'label' => $label, 'kind' => 'manual', 'system' => 0, 'created_at' => now(),
                    ]);
                }
            }
        }
        DB::table('orders')->update(['discount_pct' => 0, 'surcharge_pct' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_customers');
        Schema::dropIfExists('discount_presets');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('price_categories');
    }
};
