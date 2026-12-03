<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('notices') || Schema::create('notices', function (Blueprint $table) {
            $table->increments('id');
            $table->string('level', 10)->default('info');            // info | warning | critical
            $table->string('title', 80);
            $table->string('body', 240)->nullable();
            $table->dateTime('starts_at')->nullable();                // null = from now
            $table->dateTime('ends_at')->nullable();                  // null = until removed
            $table->boolean('show_on_login')->default(true);
            $table->unsignedInteger('created_by_staff_id')->nullable();
            $table->timestamps();
            $table->index(['ends_at', 'starts_at'], 'idx_notices_window');
        });

        // Existing installs: register the permission and give it to whoever already manages plugins (the managers).
        if (Schema::hasTable('permissions') && Schema::hasTable('staff_permissions')) {
            DB::table('permissions')->updateOrInsert(['code' => 'NOTICE_MANAGE'], ['label' => 'Post and remove announcements shown on the sign-in screen']);
            foreach (DB::table('staff_permissions')->where('permission_code', 'PLUGIN_MANAGE')->pluck('staff_id') as $id) {
                DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => 'NOTICE_MANAGE'], []);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
        if (Schema::hasTable('staff_permissions')) {
            DB::table('staff_permissions')->where('permission_code', 'NOTICE_MANAGE')->delete();
        }
        Schema::hasTable('permissions') && DB::table('permissions')->where('code', 'NOTICE_MANAGE')->delete();
    }
};
