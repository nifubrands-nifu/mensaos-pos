<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8: installed plugins, the payments ledger and its event trail. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('plugins') || Schema::create('plugins', function (Blueprint $table) {
            $table->string('id', 60)->primary();            // the manifest id, e.g. mpesa-daraja
            $table->string('name', 120);
            $table->string('version', 30);
            $table->string('type', 30);                      // payment (more types later)
            $table->boolean('enabled')->default(false);
            $table->longText('config')->nullable();          // encrypted JSON; secrets never leave the server
            $table->string('health', 20)->default('unknown'); // unknown | ok | error | missing
            $table->string('health_message', 255)->nullable();
            $table->dateTime('health_checked_at')->nullable();
            $table->json('manifest')->nullable();
            $table->dateTime('installed_at')->useCurrent();
            $table->timestamps();
        });

        Schema::hasTable('payments') || Schema::create('payments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id')->index();
            $table->string('plugin_id', 60)->index();
            $table->string('method', 30);                    // cash | mobile_money | card ... from the plugin
            $table->string('tender_label', 80);
            $table->decimal('amount', 10, 2);                // applied to the order
            $table->decimal('tendered', 10, 2)->nullable();  // cash handed over
            $table->decimal('change_given', 10, 2)->nullable();
            $table->char('currency', 3);
            $table->string('status', 12)->default('pending')->index();   // pending | succeeded | failed | cancelled
            $table->string('merchant_ref', 60)->unique();    // what we send the provider
            $table->string('reference', 100)->nullable()->index();       // the provider's id for it
            $table->string('receipt', 100)->nullable();      // provider confirmation / receipt number
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->string('payer', 60)->nullable();
            $table->unsignedInteger('staff_id')->nullable();
            $table->string('message', 255)->nullable();
            $table->json('meta')->nullable();
            $table->dateTime('last_polled_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::hasTable('payment_events') || Schema::create('payment_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('payment_id')->index();
            $table->string('type', 30);                      // started | status | webhook | cancelled | late_success ...
            $table->string('status_after', 12)->nullable();
            $table->json('detail')->nullable();
            $table->dateTime('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('plugins');
    }
};
