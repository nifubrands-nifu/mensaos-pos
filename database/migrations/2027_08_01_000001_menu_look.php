<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pictures and colours for the menu buttons, and the Back Office code of a quick menu. Pictures are files; rows hold their hash. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $t) {
            Schema::hasColumn('categories', 'image_sha') || $t->string('image_sha', 40)->nullable();
        });
        Schema::table('items', function (Blueprint $t) {
            Schema::hasColumn('items', 'color') || $t->string('color', 9)->nullable();
            Schema::hasColumn('items', 'image_sha') || $t->string('image_sha', 40)->nullable();
        });
        Schema::table('quick_menus', function (Blueprint $t) {
            Schema::hasColumn('quick_menus', 'external_code') || $t->string('external_code', 40)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('categories', fn (Blueprint $t) => $t->dropColumn('image_sha'));
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['color', 'image_sha']));
        Schema::table('quick_menus', fn (Blueprint $t) => $t->dropColumn('external_code'));
    }
};
