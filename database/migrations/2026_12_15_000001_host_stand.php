<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            Schema::hasColumn('reservations', 'external_number') || $t->string('external_number', 30)->nullable()->unique();   // the Back Office's RSV number
            Schema::hasColumn('reservations', 'source') || $t->string('source', 10)->default('pos');                           // pos, online, staff (from the Back Office)
            Schema::hasColumn('reservations', 'arrived_at') || $t->dateTime('arrived_at')->nullable();                         // the guest is at the host stand
        });
        // Reservations that come from the Back Office have no till employee behind them.
        Schema::table('reservations', fn (Blueprint $t) => $t->unsignedInteger('created_by_staff_id')->nullable()->change());

        Schema::hasTable('waitlist_entries') || Schema::create('waitlist_entries', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name', 80);
            $t->string('phone', 30)->nullable();
            $t->unsignedSmallInteger('party_size');
            $t->unsignedSmallInteger('quoted_minutes')->nullable();
            $t->string('notes', 250)->nullable();
            $t->string('status', 10)->default('waiting')->index();      // waiting, seated, left
            $t->dateTime('joined_at');
            $t->dateTime('closed_at')->nullable();
            $t->unsignedInteger('order_id')->nullable();
            $t->unsignedInteger('created_by_staff_id')->nullable();
            $t->string('left_reason', 120)->nullable();
            $t->timestamps();
        });

        // Layout setups: a named arrangement of the floor (lunch, evening, wedding, ...). Tables are real rows; a setup only remembers where each one goes.
        Schema::hasTable('floor_layouts') || Schema::create('floor_layouts', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name', 60)->unique();
            $t->boolean('is_current')->default(false);
            $t->unsignedInteger('created_by_staff_id')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('floor_layout_tables') || Schema::create('floor_layout_tables', function (Blueprint $t) {
            $t->unsignedInteger('layout_id');
            $t->unsignedInteger('table_id');
            $t->decimal('pos_x', 5, 2);
            $t->decimal('pos_y', 5, 2);
            $t->string('shape', 10)->default('square');
            $t->primary(['layout_id', 'table_id']);
            $t->foreign('layout_id')->references('id')->on('floor_layouts')->cascadeOnDelete();
            $t->foreign('table_id')->references('id')->on('restaurant_tables')->cascadeOnDelete();
        });

        // The permission to rearrange the floor, given to managers that already exist (new installs get it from the seeders).
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->updateOrInsert(['code' => 'FLOOR_LAYOUT'], ['label' => 'Rearrange the floor plan and manage layout setups']);
            if (Schema::hasTable('staff_permissions') && Schema::hasTable('staff')) {
                foreach (DB::table('staff')->where('role', 'manager')->pluck('id') as $id) {
                    DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => 'FLOOR_LAYOUT'], []);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('floor_layout_tables');
        Schema::dropIfExists('floor_layouts');
        Schema::dropIfExists('waitlist_entries');
        if (Schema::hasTable('staff_permissions')) {
            DB::table('staff_permissions')->where('permission_code', 'FLOOR_LAYOUT')->delete();
        }
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('code', 'FLOOR_LAYOUT')->delete();
        }
        Schema::table('reservations', function (Blueprint $t) {
            Schema::hasColumn('reservations', 'external_number') && $t->dropUnique(['external_number']);
            $t->dropColumn(array_values(array_filter(['external_number', 'source', 'arrived_at'], fn ($c) => Schema::hasColumn('reservations', $c))));
        });
    }
};
