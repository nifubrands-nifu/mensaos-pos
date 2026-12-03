<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * KDS and Kitchen Management (developer guide): standards (SKT/SDPT/SOPT), the two-stage bump with a personal KDS code,
 * ready-bump classification, load level, and the inventory side (semi-finished batches, shelf life, storage, movements).
 * The POS owns this schema; the standalone KDS app reads it and changes it only through the POS station API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('kds_settings') || Schema::create('kds_settings', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->text('value');                                                 // JSON
            $t->timestamp('updated_at')->nullable();
        });
        Schema::hasTable('kds_dish_groups') || Schema::create('kds_dish_groups', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->unsignedInteger('sdpt_sec')->nullable();                      // null = the kitchen SKT
            $t->timestamps();
        });
        if (! Schema::hasColumn('items', 'kds_group_id')) {
            Schema::table('items', function (Blueprint $t) {
                $t->unsignedBigInteger('kds_group_id')->nullable()->index();
                $t->unsignedInteger('sdpt_override_sec')->nullable();
            });
        }
        if (Schema::hasTable('production_places') && ! Schema::hasColumn('production_places', 'capacity')) {
            Schema::table('production_places', fn (Blueprint $t) => $t->unsignedSmallInteger('capacity')->default(2));   // how many dishes the station cooks at once
        }
        Schema::hasTable('kds_standard_versions') || Schema::create('kds_standard_versions', function (Blueprint $t) {
            $t->id();
            $t->string('entity', 20);                                          // kitchen, group, item
            $t->unsignedBigInteger('entity_id')->default(0);
            $t->unsignedInteger('value_sec')->nullable();
            $t->timestamp('valid_from');
            $t->timestamp('valid_to')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->index(['entity', 'entity_id']);
        });

        // One personal code per person (4 to 6 digits, hashed). Five wrong tries lock it until a manager resets it.
        Schema::hasTable('kds_codes') || Schema::create('kds_codes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id')->unique();
            $t->string('code_hash', 100);
            $t->unsignedTinyInteger('failed')->default(0);
            $t->timestamp('locked_at')->nullable();
            $t->timestamps();
        });

        // The ticket is the kitchen print job. Everything the guide stamps on it lives here, frozen at the moment it happens.
        Schema::table('print_jobs', function (Blueprint $t) {
            Schema::hasColumn('print_jobs', 'sopt_sec') || $t->unsignedInteger('sopt_sec')->nullable();           // strict order standard, frozen at fire time
            Schema::hasColumn('print_jobs', 'target_sec') || $t->unsignedInteger('target_sec')->nullable();       // sopt x load multiplier in force at fire time
            Schema::hasColumn('print_jobs', 'load_level') || $t->string('load_level', 10)->nullable();
            Schema::hasColumn('print_jobs', 'preparing_by') || $t->unsignedBigInteger('preparing_by')->nullable();
            Schema::hasColumn('print_jobs', 'preparing_at') || $t->timestamp('preparing_at')->nullable();
            Schema::hasColumn('print_jobs', 'ready_at') || $t->timestamp('ready_at')->nullable();
            Schema::hasColumn('print_jobs', 'ready_by') || $t->unsignedBigInteger('ready_by')->nullable();
            Schema::hasColumn('print_jobs', 'wait_sec') || $t->unsignedInteger('wait_sec')->nullable();
            Schema::hasColumn('print_jobs', 'prep_sec') || $t->unsignedInteger('prep_sec')->nullable();
            Schema::hasColumn('print_jobs', 'class_strict') || $t->string('class_strict', 12)->nullable();        // early, on_time, late, very_late, very_very_late
            Schema::hasColumn('print_jobs', 'class_adjusted') || $t->string('class_adjusted', 12)->nullable();
            Schema::hasColumn('print_jobs', 'reason_code') || $t->string('reason_code', 30)->nullable();
            Schema::hasColumn('print_jobs', 'bulk_bump') || $t->boolean('bulk_bump')->default(false);
        });

        // An append-only log: stage changes, rejected codes, alerts raised and acknowledged, batch events.
        Schema::hasTable('kds_events') || Schema::create('kds_events', function (Blueprint $t) {
            $t->id();
            $t->string('type', 40)->index();
            $t->unsignedBigInteger('ticket_id')->nullable()->index();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->text('payload')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });
        Schema::hasTable('kds_load_log') || Schema::create('kds_load_log', function (Blueprint $t) {
            $t->id();
            $t->timestamp('at')->index();
            $t->unsignedSmallInteger('kli');
            $t->string('level', 10);                                           // the level in force (after the 10 minute hold)
            $t->unsignedSmallInteger('open_items')->default(0);
        });

        // Inventory side: storage, semi-finished (prep) items, batches and their movements.
        Schema::hasTable('kds_storages') || Schema::create('kds_storages', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60)->unique();
            $t->string('kind', 12)->default('chiller');                        // chiller, freezer, dry, prep
            $t->decimal('min_c', 5, 1)->nullable();
            $t->decimal('max_c', 5, 1)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::hasTable('kds_temp_logs') || Schema::create('kds_temp_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('storage_id')->index();
            $t->decimal('temp_c', 5, 1);
            $t->boolean('in_range');
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->timestamp('logged_at')->index();
        });
        Schema::hasTable('kds_prep_items') || Schema::create('kds_prep_items', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();                                  // Caesar salad mix, Marinated ribs, Tomato sauce...
            $t->string('unit', 12)->default('kg');
            $t->decimal('batch_qty', 10, 3)->default(1);                        // usual batch size
            $t->unsignedInteger('shelf_life_sec');                              // how long a batch stays fresh
            $t->unsignedBigInteger('storage_id')->nullable();
            $t->text('inputs')->nullable();                                     // JSON [{ingredient_id, qty_per_unit}] taken from stock when a batch is made
            $t->text('steps')->nullable();                                      // SKOP: JSON [{text, minutes?, ccp?}]
            $t->boolean('is_active')->default(true);
            $t->string('external_code', 60)->nullable();
            $t->timestamps();
        });
        Schema::hasTable('kds_batches') || Schema::create('kds_batches', function (Blueprint $t) {
            $t->id();
            $t->string('batch_no', 30)->unique();                              // B-YYMMDD-001
            $t->unsignedBigInteger('prep_item_id')->index();
            $t->string('name', 100);
            $t->decimal('qty', 10, 3);
            $t->decimal('remaining', 10, 3);
            $t->string('unit', 12);
            $t->timestamp('produced_at');
            $t->unsignedInteger('shelf_life_sec');
            $t->timestamp('expires_at')->index();
            $t->unsignedBigInteger('chef_id')->nullable();
            $t->unsignedBigInteger('storage_id')->nullable();
            $t->string('status', 10)->default('fresh');                        // fresh, expiring, expired, used, wasted
            $t->string('note', 200)->nullable();
            $t->timestamps();
            $t->index(['status', 'expires_at']);
        });
        Schema::hasTable('kds_batch_movements') || Schema::create('kds_batch_movements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('batch_id')->index();
            $t->string('type', 12);                                            // produced, used, wasted, moved, adjusted
            $t->decimal('qty', 10, 3);
            $t->string('reason', 60)->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        if (Schema::hasTable('permissions')) {
            foreach (['KDS_MANAGE' => 'Kitchen display: standards, bands, load, voice, reason codes, KDS code resets', 'KDS_INVENTORY' => 'Kitchen display inventory: write off or move a batch, log temperatures, counts', 'KDS_REPORTS' => 'Kitchen display: visual reports and chef metrics'] as $code => $label) {
                DB::table('permissions')->updateOrInsert(['code' => $code], ['label' => $label]);
                if (Schema::hasTable('staff_permissions') && Schema::hasTable('staff')) {
                    foreach (DB::table('staff')->where('role', 'manager')->pluck('id') as $id) {
                        DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => $code], []);
                    }
                }
            }
        }
        // Starting storage so the board is not empty on a fresh till.
        if (DB::table('kds_storages')->count() === 0) {
            $now = now();
            foreach ([['Walk-in chiller', 'chiller', 0, 5], ['Freezer', 'freezer', -25, -15], ['Prep fridge', 'prep', 0, 5], ['Dry store', 'dry', null, null]] as [$n, $k, $lo, $hi]) {
                DB::table('kds_storages')->insert(['name' => $n, 'kind' => $k, 'min_c' => $lo, 'max_c' => $hi, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        foreach (['kds_batch_movements', 'kds_batches', 'kds_prep_items', 'kds_temp_logs', 'kds_storages', 'kds_load_log', 'kds_events', 'kds_codes', 'kds_standard_versions', 'kds_dish_groups', 'kds_settings'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('print_jobs', fn (Blueprint $t) => $t->dropColumn(['sopt_sec', 'target_sec', 'load_level', 'preparing_by', 'preparing_at', 'ready_at', 'ready_by', 'wait_sec', 'prep_sec', 'class_strict', 'class_adjusted', 'reason_code', 'bulk_bump']));
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['kds_group_id', 'sdpt_override_sec']));
        Schema::hasColumn('production_places', 'capacity') && Schema::table('production_places', fn (Blueprint $t) => $t->dropColumn('capacity'));
        if (Schema::hasTable('staff_permissions')) {
            DB::table('staff_permissions')->whereIn('permission_code', ['KDS_MANAGE', 'KDS_INVENTORY', 'KDS_REPORTS'])->delete();
        }
        Schema::hasTable('permissions') && DB::table('permissions')->whereIn('code', ['KDS_MANAGE', 'KDS_INVENTORY', 'KDS_REPORTS'])->delete();
    }
};
