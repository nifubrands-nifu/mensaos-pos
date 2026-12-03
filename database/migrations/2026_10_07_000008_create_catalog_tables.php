<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // hasTable() guards: MySQL DDL isn't transactional (see the other migrations).
        Schema::hasTable('price_lists') || Schema::create('price_lists', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('priority')->default(0);   // higher wins among lists active now
            $table->json('days')->nullable();                       // ISO weekdays 1..7; null = every day
            $table->time('starts_at')->nullable();                  // null = all day; from > to means overnight
            $table->time('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::hasTable('size_scales') || Schema::create('size_scales', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->string('name', 80);
        });

        Schema::hasTable('sizes') || Schema::create('sizes', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('size_scale_id');
            $table->string('name', 40);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_default')->default(false);

            $table->foreign('size_scale_id')->references('id')->on('size_scales')->cascadeOnDelete();
            $table->unique(['size_scale_id', 'name']);
        });

        Schema::hasTable('modifier_groups') || Schema::create('modifier_groups', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->string('title', 80);
            $table->unsignedSmallInteger('min_select')->default(0);
            $table->unsignedSmallInteger('max_select')->nullable();   // null = unlimited
        });

        Schema::hasTable('modifier_options') || Schema::create('modifier_options', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('modifier_group_id');
            $table->string('name', 80);
            $table->decimal('price_delta', 10, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('position')->default(0);

            $table->foreign('modifier_group_id')->references('id')->on('modifier_groups')->cascadeOnDelete();
            $table->unique(['modifier_group_id', 'name']);
        });

        Schema::hasTable('items') || Schema::create('items', function (Blueprint $table) {
            $table->increments('id');
            $table->string('sku', 60)->unique();
            $table->string('name', 120)->unique();   // the Order Screen still looks items up by name
            $table->string('icon', 30)->nullable();
            $table->string('course', 30)->default('Main');
            $table->boolean('has_allergens')->default(false);
            $table->json('allergens')->nullable();
            $table->string('weight', 30)->nullable();
            $table->text('description')->nullable();
            $table->json('nutrition')->nullable();
            $table->unsignedInteger('size_scale_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('size_scale_id')->references('id')->on('size_scales');
        });

        Schema::hasTable('item_prices') || Schema::create('item_prices', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('price_list_id');
            $table->unsignedInteger('item_id');
            $table->unsignedInteger('size_id')->nullable();
            $table->decimal('price', 10, 2);

            $table->foreign('price_list_id')->references('id')->on('price_lists')->cascadeOnDelete();
            $table->foreign('item_id')->references('id')->on('items')->cascadeOnDelete();
            $table->foreign('size_id')->references('id')->on('sizes')->cascadeOnDelete();
            $table->index(['item_id', 'price_list_id']);
        });

        Schema::hasTable('item_modifier_groups') || Schema::create('item_modifier_groups', function (Blueprint $table) {
            $table->unsignedInteger('item_id');
            $table->unsignedInteger('modifier_group_id');
            $table->unsignedSmallInteger('position')->default(0);

            $table->primary(['item_id', 'modifier_group_id']);
            $table->foreign('item_id')->references('id')->on('items')->cascadeOnDelete();
            $table->foreign('modifier_group_id')->references('id')->on('modifier_groups')->cascadeOnDelete();
        });

        Schema::hasTable('categories') || Schema::create('categories', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->unsignedInteger('parent_id')->nullable();
            $table->string('name', 80);
            $table->string('color', 9)->nullable();     // classifier colour on the out-of-stock page
            $table->boolean('is_light')->default(false);
            $table->unsignedSmallInteger('position')->default(0);

            $table->foreign('parent_id')->references('id')->on('categories')->cascadeOnDelete();
        });

        // An item can be listed in several categories; category_id NULL = a root-level item.
        Schema::hasTable('category_items') || Schema::create('category_items', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('category_id')->nullable();
            $table->unsignedInteger('item_id');
            $table->unsignedSmallInteger('position')->default(0);

            $table->foreign('category_id')->references('id')->on('categories')->cascadeOnDelete();
            $table->foreign('item_id')->references('id')->on('items')->cascadeOnDelete();
            $table->index(['category_id', 'position']);
        });

        Schema::hasTable('quick_menus') || Schema::create('quick_menus', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40)->unique();
            $table->string('name', 60);
            $table->unsignedSmallInteger('position')->default(0);
        });

        Schema::hasTable('quick_menu_items') || Schema::create('quick_menu_items', function (Blueprint $table) {
            $table->unsignedInteger('quick_menu_id');
            $table->unsignedInteger('item_id');
            $table->unsignedSmallInteger('position')->default(0);

            $table->primary(['quick_menu_id', 'item_id']);
            $table->foreign('quick_menu_id')->references('id')->on('quick_menus')->cascadeOnDelete();
            $table->foreign('item_id')->references('id')->on('items')->cascadeOnDelete();
        });

        // Out-of-stock: one row per listed item. balance NULL = fully out.
        Schema::hasTable('out_of_stock') || Schema::create('out_of_stock', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('item_id')->unique();
            $table->decimal('balance', 10, 3)->nullable();
            $table->unsignedInteger('set_by_staff_id')->nullable();
            $table->timestamps();

            $table->foreign('item_id')->references('id')->on('items')->cascadeOnDelete();
            $table->foreign('set_by_staff_id')->references('id')->on('staff')->nullOnDelete();
        });
    }

    public function down(): void
    {
        foreach ([
            'out_of_stock', 'quick_menu_items', 'quick_menus', 'category_items', 'categories',
            'item_modifier_groups', 'item_prices', 'items', 'modifier_options', 'modifier_groups',
            'sizes', 'size_scales', 'price_lists',
        ] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
