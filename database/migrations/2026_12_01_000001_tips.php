<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tips and charitable contributions: recorded against a payment, never part of the order total or revenue. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('tips') || Schema::create('tips', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('order_id')->index();
            $table->unsignedInteger('payment_id')->index();
            $table->string('kind', 10);                         // tip | charity
            $table->string('method', 30);                       // copied from the payment, so reports group by how it was paid
            $table->string('tender_label', 80);
            $table->decimal('amount', 10, 2);
            $table->char('currency', 3);
            $table->unsignedInteger('shift_id')->nullable()->index();
            $table->unsignedInteger('waiter_id')->nullable();    // who the tip is for
            $table->unsignedInteger('staff_id');                 // who recorded it
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->string('voided_reason', 200)->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->unsignedInteger('voided_by_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tips');
    }
};
