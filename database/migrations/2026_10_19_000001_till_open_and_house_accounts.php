<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 10m: explicit till opening (with an opening amount and a comment), orders carried to the next shift, house accounts (staff to pay, complimentary...). */
return new class extends Migration
{
    private const PERMS = [
        'CASH_OPEN_TILL' => 'Open a till shift (opening amount and comment). Payments need an open shift',
        'SHIFT_CARRY_ORDERS' => 'Move orders that are still open to the next shift when closing a till',
        'HOUSE_ACCOUNT_CHARGE' => 'Settle a bill to a house account (staff to pay, complimentary...)',
        'HOUSE_ACCOUNT_MANAGE' => 'Set up house accounts, record repayments, allow a charge above a limit',
    ];

    public function up(): void
    {
        if (Schema::hasTable('till_shifts') && ! Schema::hasColumn('till_shifts', 'open_note')) {
            Schema::table('till_shifts', function (Blueprint $t) {
                $t->string('open_note', 250)->nullable();            // what the opening money is: float, change fund...
                $t->unsignedBigInteger('opened_by_id')->nullable();
            });
        }
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'carried_from_shift_id')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->unsignedBigInteger('carried_from_shift_id')->nullable()->index();
                $t->timestamp('carried_at')->nullable();
            });
        }

        Schema::hasTable('house_accounts') || Schema::create('house_accounts', function (Blueprint $t) {
            $t->increments('id');
            $t->string('kind', 14);                                  // staff | complimentary | other
            $t->string('name', 100);
            $t->unsignedInteger('staff_id')->nullable()->unique();   // the employee, for kind = staff
            $t->decimal('debt_limit', 10, 2)->nullable();            // optional: the most the account may owe
            $t->string('notes', 300)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::hasTable('house_account_entries') || Schema::create('house_account_entries', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('account_id')->index();
            $t->string('type', 12);                                  // charge | repayment
            $t->decimal('amount', 10, 2);
            $t->unsignedInteger('order_id')->nullable()->index();
            $t->unsignedInteger('payment_id')->nullable();
            $t->string('method', 12)->nullable();                    // repayment: payroll | cash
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
            $grant = fn (string $holders, array $codes) => DB::table('staff_permissions')->where('permission_code', $holders)->pluck('staff_id')->each(
                fn ($id) => collect($codes)->each(fn ($c) => DB::table('staff_permissions')->updateOrInsert(['staff_id' => $id, 'permission_code' => $c], [])));
            $grant('PAYMENT_TAKE', ['CASH_OPEN_TILL']);
            $grant('CASH_CLOSE_TILL', ['SHIFT_CARRY_ORDERS', 'HOUSE_ACCOUNT_CHARGE', 'HOUSE_ACCOUNT_MANAGE']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('house_account_entries');
        Schema::dropIfExists('house_accounts');
        if (Schema::hasTable('permissions')) {
            DB::table('staff_permissions')->whereIn('permission_code', array_keys(self::PERMS))->delete();
            DB::table('permissions')->whereIn('code', array_keys(self::PERMS))->delete();
        }
    }
};
