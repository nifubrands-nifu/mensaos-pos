<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bearer tokens for the phone apps (API v1). Only a hash is kept. A token dies with the attendance session it was made in.
        Schema::create('staff_tokens', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id')->index();
            $t->string('token_hash', 64)->unique();
            $t->string('device_name', 60)->nullable();
            $t->unsignedBigInteger('attendance_session_id');
            $t->string('last_ip', 45)->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        // What a person should be told, kept until read (the app polls it; Web Push is the extra nudge when the app is closed).
        Schema::create('staff_notifications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id')->index();
            $t->string('kind', 30);
            $t->string('title', 80);
            $t->string('body', 200)->nullable();
            $t->text('data')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id')->index();
            $t->string('endpoint_hash', 64)->unique();
            $t->text('endpoint');
            $t->string('p256dh', 120);
            $t->string('auth', 40);
            $t->string('user_agent', 120)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('staff_notifications');
        Schema::dropIfExists('staff_tokens');
    }
};
