<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_movements', function (Blueprint $t) {
            $t->string('type_code', 40)->nullable();    // the Back Office movement type chosen, with its name as it was when used
            $t->string('type_name', 80)->nullable();
            $t->string('reference', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cash_movements', fn (Blueprint $t) => $t->dropColumn(['type_code', 'type_name', 'reference']));
    }
};
