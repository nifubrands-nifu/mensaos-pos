<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gives audit rows the shape the Functional Spec asks for (actor, action, entity,
 * before/after, reason) without breaking existing rows: event-specific detail
 * stays in `payload`, the common fields become real, queryable columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            if (! Schema::hasColumn('audit_log', 'entity_type')) {
                $table->string('entity_type', 40)->nullable()->after('event_type');
                $table->unsignedBigInteger('entity_id')->nullable()->after('entity_type');
                $table->string('reason', 255)->nullable()->after('authorizing_staff_id');
                $table->json('before_json')->nullable()->after('reason');
                $table->json('after_json')->nullable()->after('before_json');
                $table->string('request_id', 64)->nullable()->after('payload');
                $table->string('ip_address', 45)->nullable()->after('request_id');
                $table->index(['entity_type', 'entity_id'], 'idx_audit_entity');
                $table->index('actor_staff_id', 'idx_audit_actor');
                $table->index('created_at', 'idx_audit_created');
            }
        });
    }

    public function down(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            $table->dropIndex('idx_audit_entity');
            $table->dropIndex('idx_audit_actor');
            $table->dropIndex('idx_audit_created');
            $table->dropColumn(['entity_type', 'entity_id', 'reason', 'before_json', 'after_json', 'request_id', 'ip_address']);
        });
    }
};
