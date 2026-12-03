<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen: which chef prepares each line, when it was ready, and the steps a collection or delivery order has been through.
 * A line now runs queued -> cooking (shown as "Preparing", needs a chef) -> ready (bumped by the kitchen) -> served.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $t) {
            Schema::hasColumn('order_items', 'chef_id') || $t->unsignedInteger('chef_id')->nullable()->index();
            Schema::hasColumn('order_items', 'assigned_at') || $t->timestamp('assigned_at')->nullable();
            Schema::hasColumn('order_items', 'ready_at') || $t->timestamp('ready_at')->nullable();
        });
        Schema::table('orders', function (Blueprint $t) {
            Schema::hasColumn('orders', 'delco_steps_done') || $t->text('delco_steps_done')->nullable();      // JSON {code: ISO time} for steps staff confirm by hand
        });

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->updateOrInsert(['code' => 'KITCHEN_COOK'], ['label' => 'Prepare meals: appears in the chef list on the kitchen display']);
            if (Schema::hasTable('staff_permissions') && Schema::hasTable('staff')) {
                foreach (DB::table('staff')->where('role', 'manager')->pluck('id') as $id) {
                    DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => 'KITCHEN_COOK'], []);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn(['chef_id', 'assigned_at', 'ready_at']));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('delco_steps_done'));
        if (Schema::hasTable('staff_permissions')) {
            DB::table('staff_permissions')->where('permission_code', 'KITCHEN_COOK')->delete();
        }
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('code', 'KITCHEN_COOK')->delete();
        }
    }
};
