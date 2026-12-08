<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the Back Office says a person's till opens on after sign-in, and which advanced-menu buttons they see (null = everything their rights allow). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $t) {
            $t->string('home_screen', 20)->nullable();
            $t->json('menu_scope')->nullable();
            $t->boolean('settle_extra')->default(false);      // Back Office allows more than one cashier to settle bills on a shift
            $t->boolean('settle_override')->default(false);   // manager / owner may settle bills whoever the cashier is
        });
        Schema::table('till_shifts', function (Blueprint $t) {
            $t->foreignId('cashier_staff_id')->nullable();    // the cashier of record: whoever settled the first order, until they are changed or clock out
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $t) {
            $t->dropColumn(['home_screen', 'menu_scope', 'settle_extra', 'settle_override']);
        });
        Schema::table('till_shifts', fn (Blueprint $t) => $t->dropColumn('cashier_staff_id'));
    }
};
