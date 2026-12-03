<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS only. A refund is reported to the tax authority as a credit note against the original sale, so a sale can now have several ledger rows.
 * Safe to run twice, and it does nothing on a database whose fiscal_receipts table is not the POS ledger (no order_id column).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fiscal_receipts') || ! Schema::hasColumn('fiscal_receipts', 'order_id')) {
            return;
        }
        $unique = collect(Schema::getIndexes('fiscal_receipts'))->first(fn ($i) => ($i['unique'] ?? false) && ! ($i['primary'] ?? false) && $i['columns'] === ['order_id']);
        if ($unique) {
            Schema::table('fiscal_receipts', fn (Blueprint $t) => $t->dropUnique($unique['name']));
        }
        if (! Schema::hasColumn('fiscal_receipts', 'kind')) {
            Schema::table('fiscal_receipts', function (Blueprint $t) {
                $t->string('kind', 16)->default('sale')->after('order_id');                 // sale | credit_note
                $t->unsignedBigInteger('refund_id')->nullable()->unique()->after('kind');   // one credit note per refund
                $t->string('original_reference', 120)->nullable()->after('refund_id');      // the authority's number for the sale being credited
                $t->index(['order_id', 'kind']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fiscal_receipts') && Schema::hasColumn('fiscal_receipts', 'kind')) {
            Schema::table('fiscal_receipts', function (Blueprint $t) {
                $t->dropIndex(['order_id', 'kind']);
                $t->dropColumn(['kind', 'refund_id', 'original_reference']);
            });
        }
    }
};
