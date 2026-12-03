<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permission codes were created 20 characters wide; the delivery, attendance and storage rights (DELIVERY_ORDER_CREATE ...) are longer.
 * Runs before the migrations that register them. The foreign key between staff_permissions and permissions has to be dropped to change the
 * type of both sides, then put back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('staff_permissions') || DB::getDriverName() === 'sqlite') {
            return;   // SQLite does not enforce string lengths
        }
        Schema::table('staff_permissions', fn (Blueprint $t) => $t->dropForeign(['permission_code']));
        Schema::table('permissions', fn (Blueprint $t) => $t->string('code', 64)->change());
        Schema::table('staff_permissions', fn (Blueprint $t) => $t->string('permission_code', 64)->change());
        Schema::table('staff_permissions', fn (Blueprint $t) => $t->foreign('permission_code')->references('code')->on('permissions')->cascadeOnDelete());
    }

    public function down(): void
    {
        // Left wide: narrowing would truncate or reject the longer codes.
    }
};
