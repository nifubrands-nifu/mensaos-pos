<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Devices that connect to this (primary) POS over the restaurant network: other tills, waiter phones, stock and owner apps.
        Schema::create('hub_devices', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->string('kind', 12);                          // terminal | waiter | stock | owner
            $t->string('token_hash', 64)->unique();
            $t->string('last_ip', 45)->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        // One-time codes shown as a QR code on the primary till; they expire quickly.
        Schema::create('hub_pair_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code_hash', 64)->unique();
            $t->string('kind', 12);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hub_pair_codes');
        Schema::dropIfExists('hub_devices');
    }
};
