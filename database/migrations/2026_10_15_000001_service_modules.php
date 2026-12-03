<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9b: reservations and banquets, delivery orders, companies, messages, wages, barcodes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('reservations') || Schema::create('reservations', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kind', 12)->default('reservation');           // reservation | banquet
            $table->string('status', 12)->default('booked')->index();     // booked | seated | canceled | completed
            $table->dateTime('starts_at')->index();
            $table->unsignedSmallInteger('duration_minutes')->default(120);
            $table->json('table_ids')->nullable();                         // the rooms/tables set aside
            $table->unsignedSmallInteger('guests')->default(2);
            $table->string('customer_name', 120);
            $table->string('phone', 30)->nullable();
            $table->unsignedInteger('customer_id')->nullable();
            $table->string('comments', 500)->nullable();
            $table->decimal('prepaid', 10, 2)->default(0);                 // money already received for it (recorded, not a payment)
            $table->unsignedInteger('order_id')->nullable();               // the order opened when they were seated
            $table->unsignedInteger('created_by_staff_id');
            $table->string('cancel_reason', 250)->nullable();
            $table->timestamps();
        });

        Schema::hasTable('companies') || Schema::create('companies', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 120)->unique();
            $table->string('contact_name', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 120)->nullable();
            $table->string('address', 250)->nullable();
            $table->string('tax_pin', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'company_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->unsignedInteger('company_id')->nullable()->index();
                $table->string('email', 120)->nullable();
                $table->string('notes', 500)->nullable();
            });
        }

        Schema::hasTable('messages') || Schema::create('messages', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('from_staff_id');
            $table->unsignedInteger('to_staff_id')->index();               // one row per recipient
            $table->string('subject', 120)->nullable();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        if (Schema::hasTable('staff') && ! Schema::hasColumn('staff', 'hourly_rate')) {
            Schema::table('staff', function (Blueprint $table) {
                $table->decimal('hourly_rate', 10, 2)->nullable();         // shown on the personal page behind F_VPSD
            });
        }

        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'fulfilment')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('fulfilment', 10)->default('pickup');       // take-out orders: pickup | delivery (a "Delco" order)
                $table->string('delivery_address', 250)->nullable();
                $table->string('delivery_status', 12)->nullable();         // new | dispatched | delivered
                $table->unsignedInteger('courier_staff_id')->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
            });
        }

        if (Schema::hasTable('items') && ! Schema::hasColumn('items', 'barcode')) {
            Schema::table('items', function (Blueprint $table) {
                $table->string('barcode', 40)->nullable()->unique();
            });
        }
        Schema::hasTable('barcode_jobs') || Schema::create('barcode_jobs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('item_id');
            $table->string('barcode', 40);
            $table->string('label_name', 120);
            $table->decimal('price', 10, 2)->nullable();
            $table->unsignedSmallInteger('qty');
            $table->string('status', 12)->default('pending');              // pending until a person confirms the labels came out
            $table->unsignedInteger('staff_id');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barcode_jobs');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('companies');
        Schema::dropIfExists('reservations');
    }
};
