<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which taxes and levies an item or a category is exempt from (codes from the Back Office), and the tax lines printed on a guest bill. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('items', 'exempt_taxes') || Schema::table('items', function (Blueprint $t) {
            $t->json('exempt_taxes')->nullable();
            $t->boolean('own_tax_only')->default(false);
        });
        Schema::hasColumn('categories', 'exempt_taxes') || Schema::table('categories', function (Blueprint $t) {
            $t->json('exempt_taxes')->nullable();
        });
        Schema::hasColumn('guest_bills', 'tax_lines') || Schema::table('guest_bills', function (Blueprint $t) {
            $t->json('tax_lines')->nullable();
        });
    }

    public function down(): void {}
};
