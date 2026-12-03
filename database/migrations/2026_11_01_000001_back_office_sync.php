<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What happened here that the back office has to hear about. event_id is stable ("payment.succeeded:17"),
        // so recording the same fact twice, or sending it twice, is harmless.
        Schema::create('sync_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('event_id', 80)->unique();
            $t->string('type', 40);
            $t->timestamp('occurred_at');
            $t->json('payload');
            $t->timestamp('sent_at')->nullable()->index();
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        // applied_version, package (the last verified package), last_pull_at, last_push_at, last_error, warnings
        Schema::create('sync_kv', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->longText('value')->nullable();
        });
        Schema::table('house_accounts', function (Blueprint $t) {
            $t->string('external_code', 80)->nullable()->unique();   // set when the back office owns the account
        });
        Schema::table('deletion_reasons', function (Blueprint $t) {
            $t->boolean('is_active')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('deletion_reasons', fn (Blueprint $t) => $t->dropColumn('is_active'));
        Schema::table('house_accounts', fn (Blueprint $t) => $t->dropColumn('external_code'));
        Schema::dropIfExists('sync_kv');
        Schema::dropIfExists('sync_outbox');
    }
};
