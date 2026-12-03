<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Existing installs: register ORDER_VOID and give it to everyone who may already close an order unpaid (the managers). */
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('staff_permissions')) {
            return;
        }
        DB::table('permissions')->updateOrInsert(['code' => 'ORDER_VOID'], ['label' => 'Void a whole order (cancel it, with a reason)']);
        foreach (DB::table('staff_permissions')->where('permission_code', 'ORDER_CLOSE_UNPAID')->pluck('staff_id') as $id) {
            DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => 'ORDER_VOID'], []);
        }
    }

    public function down(): void
    {
        Schema::hasTable('staff_permissions') && DB::table('staff_permissions')->where('permission_code', 'ORDER_VOID')->delete();
        Schema::hasTable('permissions') && DB::table('permissions')->where('code', 'ORDER_VOID')->delete();
    }
};
