<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Event tickets sold at this till, counted in the cashier's shift (cash tickets add to the drawer).
        Schema::hasTable('shift_ticket_sales') || Schema::create('shift_ticket_sales', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shift_id')->index();
            $t->unsignedInteger('staff_id');
            $t->string('order_number', 40)->unique();
            $t->string('event_name', 160)->nullable();
            $t->string('method', 20);
            $t->unsignedInteger('tickets')->default(0);
            $t->decimal('amount', 12, 2);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_ticket_sales');
    }
};
