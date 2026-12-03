<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 80);
            $table->string('role', 40)->default('server');
            $table->string('pin_hash'); // bcrypt hash — PINs are never stored in plain text
            $table->boolean('is_active')->default(true);
            $table->dateTime('clocked_in_at')->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff');
    }
};
