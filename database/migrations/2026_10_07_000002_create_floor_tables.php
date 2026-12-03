<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // hasTable() guards: MySQL DDL isn't transactional, so after a half-failed run
        // the next `migrate` finishes the remaining tables instead of erroring.
        Schema::hasTable('sections') || Schema::create('sections', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 60);
            $table->integer('sort_order')->default(0);
        });

        Schema::hasTable('restaurant_tables') || Schema::create('restaurant_tables', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('section_id');
            $table->string('label', 20);
            $table->enum('shape', ['square', 'circle'])->default('square');
            $table->decimal('pos_x', 5, 2)->default(50);
            $table->decimal('pos_y', 5, 2)->default(50);
            $table->integer('seats')->default(2);

            $table->foreign('section_id')->references('id')->on('sections')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_tables');
        Schema::dropIfExists('sections');
    }
};
