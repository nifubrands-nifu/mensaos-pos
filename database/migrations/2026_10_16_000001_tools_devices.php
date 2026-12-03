<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 10: device registry, retryable print jobs, fiscal ledger, device-to-staff mapping, raw device events. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('devices')) {
            Schema::create('devices', function (Blueprint $t) {
                $t->id();
                $t->string('name', 80);
                $t->string('type', 24)->index();          // printer, cash_drawer, scanner, scale, display, payment_terminal, biometric
                $t->string('driver', 40)->default('generic');
                $t->string('host', 120)->nullable();
                $t->unsignedInteger('port')->nullable();
                $t->string('serial', 80)->nullable()->index();
                $t->text('settings')->nullable();          // json: paper width, drawer pin, ...
                $t->boolean('enabled')->default(true);
                $t->string('status', 16)->default('unknown');   // unknown, online, offline, error
                $t->string('status_message', 250)->nullable();
                $t->timestamp('last_seen_at')->nullable();
                $t->timestamp('last_checked_at')->nullable();
                $t->string('heartbeat_token', 64)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('device_assignments')) {
            Schema::create('device_assignments', function (Blueprint $t) {
                $t->id();
                $t->string('role', 40)->unique();          // kitchen_printer, receipt_printer, label_printer, cash_drawer, customer_display, ...
                $t->unsignedBigInteger('device_id')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasColumn('print_jobs', 'attempts')) {
            Schema::table('print_jobs', function (Blueprint $t) {
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->string('last_error', 250)->nullable();
                $t->timestamp('next_attempt_at')->nullable()->index();
                $t->unsignedBigInteger('device_id')->nullable();
            });
        }
        if (! Schema::hasTable('fiscal_receipts')) {
            Schema::create('fiscal_receipts', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('order_id')->unique();
                $t->string('plugin_id', 41)->nullable();
                $t->string('status', 16)->default('pending')->index();   // pending, submitted, failed (retrying), rejected (needs a person)
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->timestamp('next_attempt_at')->nullable();
                $t->string('last_error', 250)->nullable();
                $t->string('reference', 120)->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->text('payload')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('staff_device_ids')) {
            Schema::create('staff_device_ids', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('staff_id')->index();
                $t->string('device_pin', 40)->unique();    // the number the staff member is enrolled under on the reader
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('attendance_device_events')) {
            Schema::create('attendance_device_events', function (Blueprint $t) {
                $t->id();
                $t->string('plugin_id', 41);
                $t->string('device_serial', 80);
                $t->string('device_pin', 40);
                $t->string('event', 16);
                $t->timestamp('occurred_at');
                $t->unsignedBigInteger('staff_id')->nullable();
                $t->string('result', 24);
                $t->timestamps();
                $t->unique(['device_serial', 'device_pin', 'occurred_at'], 'dev_event_once');
            });
        }
    }

    public function down(): void
    {
        foreach (['attendance_device_events', 'staff_device_ids', 'fiscal_receipts', 'device_assignments', 'devices'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('print_jobs', fn (Blueprint $t) => $t->dropColumn(['attempts', 'last_error', 'next_attempt_at', 'device_id']));
    }
};
