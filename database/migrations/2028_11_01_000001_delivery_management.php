<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Delivery management: a real lifecycle on delivery and pickup orders, saved addresses, driver assignments, an append-only event log, delivery permissions. */
return new class extends Migration
{
    private const NEW_CODES = [
        'DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_EDIT', 'DELIVERY_ORDER_CANCEL', 'DELIVERY_ORDER_MANAGE', 'DELIVERY_PACK', 'DELIVERY_DRIVER', 'DELIVERY_DRIVER_ASSIGN',
        'DELIVERY_DRIVER_SELF_ASSIGN', 'DELIVERY_CLOSE', 'DELIVERY_ACTUAL_TIME_EDIT', 'DELIVERY_PROBLEM_MANAGE', 'DELIVERY_HIGH_RISK_MANAGE', 'DELIVERY_ADDRESS_REFERENCE_EDIT',
        'DELIVERY_DISCOUNT_APPLY', 'DELIVERY_EXCEPTION_APPROVE', 'PAYMENT_PREPAYMENT_DELETE', 'PAYMENT_CLOSED_ORDER_VIEW',
    ];

    public function up(): void
    {
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'delivery_state')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->string('delivery_state', 20)->nullable()->index();      // scheduled | packed | awaiting_dispatch | out | delivered | closed | cancelled (null = follows the kitchen)
                $t->unsignedInteger('delivery_version')->default(1);
                $t->unsignedInteger('delivery_customer_id')->nullable();
                $t->unsignedInteger('delivery_address_id')->nullable();
                $t->string('delivery_zone_code', 40)->nullable();
                $t->boolean('delivery_zone_override')->default(false);
                $t->integer('delivery_fee_cents')->nullable();
                $t->json('delivery_fee_json')->nullable();                  // the rule, zone, inputs and result the fee was worked out from
                $t->json('delivery_policy')->nullable();                    // payment policy, lead time, prep mode and packing as they were when the order was taken
                $t->string('delivery_notes', 500)->nullable();              // address notes: gate code, directions (printed on the driver's ticket)
                $t->string('delivery_comment', 500)->nullable();
                $t->dateTime('prep_at')->nullable();                        // when the kitchen should start
                $t->dateTime('prep_started_at')->nullable();
                $t->dateTime('packed_at')->nullable();
                $t->unsignedInteger('packed_by_staff_id')->nullable();
                $t->unsignedSmallInteger('pack_bags')->nullable();
                $t->string('pack_note', 200)->nullable();
                $t->dateTime('return_due_at')->nullable();
                $t->dateTime('returned_at')->nullable();
                $t->integer('return_cash_cents')->nullable();
                $t->string('return_note', 255)->nullable();
                $t->string('pod_type', 20)->nullable();                     // signature | otp | photo | cash | none
                $t->string('pod_note', 255)->nullable();
                $t->dateTime('delivery_closed_at')->nullable();
                $t->unsignedInteger('delivery_closed_by_staff_id')->nullable();
                $t->string('problem_comment', 1000)->nullable();
                $t->dateTime('problem_at')->nullable();
                $t->unsignedInteger('problem_by_staff_id')->nullable();
                $t->string('cancel_reason_code', 40)->nullable();
                $t->string('cancel_comment', 255)->nullable();
                $t->string('writeoff_reason_code', 40)->nullable();
                $t->unsignedInteger('high_risk_ack_by_staff_id')->nullable();
                $t->dateTime('high_risk_ack_at')->nullable();
            });
        }
        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'delivery_high_risk')) {
            Schema::table('customers', function (Blueprint $t) {
                $t->boolean('delivery_high_risk')->default(false);
                $t->string('delivery_risk_note', 255)->nullable();
                $t->string('phone_normalised', 20)->nullable()->index();
            });
        }
        if (! Schema::hasTable('delivery_addresses')) {
            Schema::create('delivery_addresses', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('customer_id')->nullable()->index();
                $t->string('phone', 30)->nullable()->index();
                $t->string('street', 120)->nullable();
                $t->string('house', 40)->nullable();
                $t->string('building', 60)->nullable();
                $t->string('unit', 40)->nullable();                         // flat / office
                $t->string('district', 80)->nullable();                     // matched to a delivery zone
                $t->string('city', 80)->nullable();
                $t->string('landmark', 120)->nullable();
                $t->string('notes', 500)->nullable();                       // access instructions, kept apart from the address
                $t->string('zone_code', 40)->nullable();
                $t->decimal('latitude', 10, 7)->nullable();
                $t->decimal('longitude', 10, 7)->nullable();
                $t->boolean('is_default')->default(false);
                $t->boolean('is_active')->default(true);
                $t->dateTime('last_used_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('delivery_assignments')) {
            Schema::create('delivery_assignments', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('order_id')->index();
                $t->unsignedInteger('driver_id')->index();
                $t->unsignedInteger('assigned_by')->nullable();
                $t->dateTime('assigned_at');
                $t->dateTime('dispatched_at')->nullable();
                $t->dateTime('released_at')->nullable();
                $t->unsignedInteger('handover_to')->nullable();
                $t->string('release_reason', 120)->nullable();
            });
        }
        if (! Schema::hasTable('delivery_events')) {
            Schema::create('delivery_events', function (Blueprint $t) {      // append-only: rows are never updated or deleted
                $t->bigIncrements('id');
                $t->unsignedInteger('order_id')->index();
                $t->string('type', 40)->index();
                $t->unsignedInteger('actor_id')->nullable();
                $t->unsignedInteger('approver_id')->nullable();
                $t->json('payload')->nullable();
                $t->string('reason', 255)->nullable();
                $t->string('correlation_id', 40)->nullable();
                $t->dateTime('occurred_at');
            });
        }

        // Existing installs: register the permissions; managers get all of them, anyone who could use the Delco screen gets the everyday ones.
        if (Schema::hasTable('permissions') && Schema::hasTable('staff_permissions')) {
            $labels = (array) config('pos.permissions', []);
            foreach (self::NEW_CODES as $c) {
                DB::table('permissions')->updateOrInsert(['code' => $c], ['label' => $labels[$c] ?? $c]);
            }
            $everyday = ['DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_EDIT', 'DELIVERY_PACK', 'DELIVERY_DRIVER', 'DELIVERY_DRIVER_ASSIGN', 'DELIVERY_DRIVER_SELF_ASSIGN'];
            foreach (DB::table('staff_permissions')->where('permission_code', 'DELIVERY_MANAGE')->pluck('staff_id') as $id) {
                $manager = DB::table('staff_permissions')->where('staff_id', $id)->where('permission_code', 'PLUGIN_MANAGE')->exists();
                foreach ($manager ? self::NEW_CODES : $everyday as $c) {
                    DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => $c], []);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_events');
        Schema::dropIfExists('delivery_assignments');
        Schema::dropIfExists('delivery_addresses');
        if (Schema::hasTable('staff_permissions')) {
            DB::table('staff_permissions')->whereIn('permission_code', self::NEW_CODES)->delete();
        }
        Schema::hasTable('permissions') && DB::table('permissions')->whereIn('code', self::NEW_CODES)->delete();
    }
};
