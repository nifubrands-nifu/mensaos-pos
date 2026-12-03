<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'fired_courses')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->json('fired_courses')->nullable();   // guest number => last course fired for that guest alone
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'fired_courses')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('fired_courses'));
        }
    }
};
