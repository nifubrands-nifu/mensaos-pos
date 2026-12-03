<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 10k: booking deposits, banquet menus, company credit accounts. */
return new class extends Migration
{
    private const PERMS = [
        'CREDIT_APPROVE' => 'Approve, limit and suspend company credit accounts; allow a charge above the limit',
        'CREDIT_CHARGE' => 'Settle a bill to a company credit account and receive payments on it',
    ];

    public function up(): void
    {
        if (Schema::hasTable('reservations') && ! Schema::hasColumn('reservations', 'company_id')) {
            Schema::table('reservations', function (Blueprint $t) {
                $t->unsignedInteger('company_id')->nullable()->index();
            });
        }

        Schema::hasTable('reservation_payments') || Schema::create('reservation_payments', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('reservation_id')->index();
            $t->string('type', 10);                                  // deposit | refund | applied
            $t->decimal('amount', 10, 2);
            $t->string('method', 20)->nullable();                    // cash | card | mobile_money | bank | other
            $t->string('reference', 100)->nullable();
            $t->string('reason', 250)->nullable();
            $t->unsignedInteger('order_id')->nullable();
            $t->unsignedInteger('payment_id')->nullable();           // the payment row an "applied" entry created on the order
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->unsignedInteger('staff_id');
            $t->unsignedInteger('authorized_by_id')->nullable();
            $t->string('idempotency_key', 64)->nullable()->unique();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::hasTable('reservation_items') || Schema::create('reservation_items', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('reservation_id')->index();
            $t->unsignedInteger('item_id');
            $t->unsignedSmallInteger('qty')->default(1);
            $t->string('note', 200)->nullable();
        });

        Schema::hasTable('banquet_menus') || Schema::create('banquet_menus', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name', 100)->unique();
            $t->string('notes', 300)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::hasTable('banquet_menu_items') || Schema::create('banquet_menu_items', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('menu_id')->index();
            $t->unsignedInteger('item_id');
            $t->unsignedSmallInteger('qty')->default(1);
            $t->boolean('per_guest')->default(true);                 // qty is per guest: scaled by the party size when applied
        });

        Schema::hasTable('credit_accounts') || Schema::create('credit_accounts', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('company_id')->unique();
            $t->decimal('credit_limit', 12, 2)->default(0);
            $t->unsignedSmallInteger('terms_days')->default(30);
            $t->string('status', 12)->default('pending');            // pending | approved | suspended
            $t->string('notes', 300)->nullable();
            $t->unsignedInteger('requested_by_staff_id')->nullable();
            $t->unsignedInteger('approved_by_staff_id')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('credit_entries') || Schema::create('credit_entries', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('account_id')->index();
            $t->string('type', 12);                                  // charge | payment
            $t->decimal('amount', 12, 2);
            $t->unsignedInteger('order_id')->nullable()->index();
            $t->unsignedInteger('payment_id')->nullable();
            $t->string('method', 20)->nullable();
            $t->string('reference', 100)->nullable();
            $t->string('note', 250)->nullable();
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->unsignedInteger('staff_id');
            $t->unsignedInteger('authorized_by_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        if (Schema::hasTable('permissions') && Schema::hasTable('staff_permissions')) {
            foreach (self::PERMS as $code => $label) {
                DB::table('permissions')->updateOrInsert(['code' => $code], ['label' => $label]);
            }
            foreach (DB::table('staff_permissions')->where('permission_code', 'ORDER_CLOSE_UNPAID')->pluck('staff_id') as $id) {
                foreach (array_keys(self::PERMS) as $code) {
                    DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => $code], []);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['credit_entries', 'credit_accounts', 'banquet_menu_items', 'banquet_menus', 'reservation_items', 'reservation_payments'] as $t) {
            Schema::dropIfExists($t);
        }
        if (Schema::hasTable('permissions')) {
            DB::table('staff_permissions')->whereIn('permission_code', array_keys(self::PERMS))->delete();
            DB::table('permissions')->whereIn('code', array_keys(self::PERMS))->delete();
        }
    }
};
