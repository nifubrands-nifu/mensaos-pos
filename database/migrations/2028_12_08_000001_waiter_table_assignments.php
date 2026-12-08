<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A waiter is given whole sections and/or single tables. A row has a section_id OR a table_id.
        Schema::hasTable('table_assignments') || Schema::create('table_assignments', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('staff_id');
            $t->unsignedInteger('section_id')->nullable();
            $t->unsignedInteger('table_id')->nullable();
            $t->unsignedInteger('assigned_by_staff_id')->nullable();
            $t->timestamps();
            $t->index('staff_id');
        });

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->updateOrInsert(['code' => 'TABLE_ASSIGN'], ['label' => 'Give waiters their tables or sections, and see every table']);
            if (Schema::hasTable('staff_permissions') && Schema::hasTable('staff')) {
                foreach (DB::table('staff')->where('role', 'manager')->pluck('id') as $id) {
                    DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => 'TABLE_ASSIGN'], []);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('table_assignments');
        if (Schema::hasTable('staff_permissions')) {
            DB::table('staff_permissions')->where('permission_code', 'TABLE_ASSIGN')->delete();
        }
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('code', 'TABLE_ASSIGN')->delete();
        }
    }
};
