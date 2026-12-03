<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Storage (shelf-life) control: batches of dishes cooked ahead, and every event on them. Item setup and rules come from the Back Office. */
return new class extends Migration
{
    private const PERMS = [
        'SHELF_COOK' => 'Storage control: register a cooked batch of a shelf-life dish and edit it within the edit window',
        'SHELF_WRITEOFF' => 'Storage control: write off expired or spoiled dishes and edit a write-off within the edit window',
        'SHELF_REPORT' => 'Storage control: view the storage control report and the risky operations report',
        'CLOSED_ORDER_CUSTOMER_VIEW' => 'See the customer and banquet details on a closed order',
    ];

    public function up(): void
    {
        Schema::hasTable('shelf_batches') || Schema::create('shelf_batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('item_id')->index();
            $t->decimal('qty', 10, 3);
            $t->decimal('remaining', 10, 3);
            $t->dateTime('cooked_at');
            $t->dateTime('expires_at')->index();
            $t->unsignedInteger('cook_staff_id')->nullable();
            $t->timestamps();
            $t->index(['item_id', 'remaining']);
        });
        Schema::hasTable('shelf_events') || Schema::create('shelf_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('item_id')->index();
            $t->unsignedBigInteger('batch_id')->nullable()->index();
            $t->string('type', 16);                                   // cook, writeoff, writeoff_all, sold, sold_expired, return, edit
            $t->decimal('qty', 10, 3);
            $t->unsignedInteger('staff_id')->nullable();
            $t->unsignedBigInteger('order_item_id')->nullable()->index();
            $t->unsignedBigInteger('edits_event_id')->nullable();     // for an edit: the event it corrected
            $t->boolean('risky')->default(false);
            $t->string('reason', 80)->nullable();
            $t->json('meta')->nullable();
            $t->dateTime('created_at')->useCurrent()->index();
        });
        if (Schema::hasTable('permissions')) {
            foreach (self::PERMS as $code => $label) {
                DB::table('permissions')->updateOrInsert(['code' => $code], ['label' => $label]);
            }
            if (Schema::hasTable('staff_permissions') && Schema::hasTable('staff')) {
                foreach (DB::table('staff')->where('role', 'manager')->pluck('id') as $id) {
                    foreach (array_keys(self::PERMS) as $code) {
                        DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => $code], []);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shelf_events');
        Schema::dropIfExists('shelf_batches');
        Schema::hasTable('staff_permissions') && DB::table('staff_permissions')->whereIn('permission_code', array_keys(self::PERMS))->delete();
        Schema::hasTable('permissions') && DB::table('permissions')->whereIn('code', array_keys(self::PERMS))->delete();
    }
};
