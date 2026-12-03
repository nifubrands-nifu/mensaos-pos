<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 5: modifiers with quantities, weighed items, courses, mixes, split items, stock movements. */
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
        // ---- stock: ingredients and recipes ---------------------------------
        Schema::hasTable('ingredients') || Schema::create('ingredients', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('unit', 8)->default('pc');            // kg, l, pc
            $table->boolean('is_container')->default(false);     // plates and bowls sold with weighed dishes
            $table->decimal('tare_kg', 8, 3)->nullable();        // container weight, subtracted from the scale reading
        });

        Schema::hasTable('recipe_components') || Schema::create('recipe_components', function (Blueprint $table) {
            $table->unsignedInteger('item_id');
            $table->unsignedInteger('ingredient_id');
            $table->decimal('qty', 12, 4);                       // per 1 unit of the item (per kg for weighed items)

            $table->primary(['item_id', 'ingredient_id']);
            $table->foreign('item_id')->references('id')->on('items')->cascadeOnDelete();
            $table->foreign('ingredient_id')->references('id')->on('ingredients');
        });

        // ---- catalog extensions --------------------------------------------
        if (! Schema::hasColumn('modifier_groups', 'is_optional_for_all')) {
            Schema::table('modifier_groups', function (Blueprint $table) {
                $table->boolean('is_optional_for_all')->default(false);   // quick chips on every eligible item
            });
        }
        if (! Schema::hasColumn('modifier_options', 'default_qty')) {
            Schema::table('modifier_options', function (Blueprint $table) {
                $table->unsignedSmallInteger('default_qty')->default(0);  // units in the standard recipe
                $table->unsignedSmallInteger('max_qty')->default(1);      // how many may be stacked
                $table->boolean('hide_if_default')->default(false);
                $table->unsignedInteger('ingredient_id')->nullable();
                $table->decimal('ingredient_qty', 12, 4)->default(1);     // stock written off per unit
                $table->foreign('ingredient_id')->references('id')->on('ingredients');
            });
            DB::table('modifier_options')->where('is_default', true)->update(['default_qty' => 1]);
        }
        Schema::hasTable('option_size_blocks') || Schema::create('option_size_blocks', function (Blueprint $table) {
            $table->unsignedInteger('modifier_option_id');
            $table->unsignedInteger('size_id');

            $table->primary(['modifier_option_id', 'size_id']);
            $table->foreign('modifier_option_id')->references('id')->on('modifier_options')->cascadeOnDelete();
            $table->foreign('size_id')->references('id')->on('sizes')->cascadeOnDelete();
        });
        if (! Schema::hasColumn('items', 'is_weighed')) {
            Schema::table('items', function (Blueprint $table) {
                $table->boolean('is_weighed')->default(false);            // price is per kg; quantity is a weight
                $table->boolean('adjust_weight_after_cook')->default(false);
                $table->string('scheme_code', 40)->nullable();            // items sharing a code share a modifier scheme (build-your-own)
                $table->boolean('is_splittable')->default(false);         // may be sold as two halves
                $table->unsignedTinyInteger('default_course_no')->nullable();
            });
        }

        // ---- order lines ----------------------------------------------------
        if (! Schema::hasColumn('order_items', 'course_no')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedTinyInteger('course_no')->default(1);     // 0 = VIP, then 1..N
                $table->unsignedTinyInteger('half')->default(0);          // modifier rows: 0 both/whole, 1 left, 2 right
                $table->unsignedSmallInteger('default_qty')->default(0);  // modifier rows: units in the recipe (snapshot)
                $table->unsignedInteger('option_id')->nullable();         // modifier rows: which option
                $table->unsignedInteger('ingredient_id')->nullable();     // container rows
                $table->unsignedInteger('split_item_id')->nullable();     // second half of a split item
                $table->boolean('is_split')->default(false);
                $table->unsignedInteger('mix_group_id')->nullable();
                $table->decimal('mix_ratio', 6, 5)->nullable();           // share of the mixed drink, sums to 1 per group
                $table->decimal('gross_qty', 10, 3)->nullable();          // weighed: scale reading before containers
                $table->string('entry_source', 10)->nullable();           // weighed: scale | barcode | manual

                $table->index('mix_group_id');
            });
            // Phase 4 modifier rows carried the parent's quantity; they now carry their own count.
            DB::table('order_items')->where('is_modifier', true)->update(['qty' => 1]);
        }

        if (! Schema::hasColumn('orders', 'fired_course')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->unsignedTinyInteger('fired_course')->default(1);  // lines of a later course wait until it is fired
            });
        }

        // ---- stock movements --------------------------------------------------
        Schema::hasTable('stock_movements') || Schema::create('stock_movements', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('ingredient_id');
            $table->unsignedInteger('order_id')->nullable();
            $table->unsignedInteger('order_item_id')->nullable();
            $table->decimal('qty', 12, 4);                              // negative = consumed, positive = returned to stock
            $table->string('reason', 30);                               // sale, return, weight_adjustment, waste
            $table->unsignedInteger('created_by_staff_id')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('ingredient_id')->references('id')->on('ingredients');
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->index(['order_item_id']);
            $table->index(['ingredient_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('option_size_blocks');
        Schema::dropIfExists('recipe_components');
        Schema::dropIfExists('ingredients');
    }
};
