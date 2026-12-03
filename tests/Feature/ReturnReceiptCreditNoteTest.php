<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\FiscalReceipt;
use App\Models\Order;
use App\Models\Plugin;
use App\Models\PrintJob;
use App\Models\Refund;

/** Return receipt printing and eTIMS credit notes. Written but never executed in the build environment. */
class ReturnReceiptCreditNoteTest extends PosApiTestCase
{
    private function closedPaid(): int
    {
        $as = 'Kerry';
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();
        $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);

        return $o;
    }

    private function enableFiscal(): void
    {
        Plugin::updateOrCreate(['id' => 'etims-vscu'], ['type' => 'fiscal', 'enabled' => true, 'name' => 'eTIMS']);
    }

    public function test_deleting_a_closed_order_queues_a_credit_note_and_one_return_receipt(): void
    {
        $this->enableFiscal();
        $o = $this->closedPaid();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('c', true)])->postJson("/api/orders/$o/closed/delete", ['reason' => 'Guest returned it', 'comment' => 'Wrong dish'])->assertOk();

        $refund = Refund::where('order_id', $o)->firstOrFail();
        $note = FiscalReceipt::where('refund_id', $refund->id)->firstOrFail();
        $this->assertSame('credit_note', $note->kind);
        $this->assertSame('credit_note', $note->payload['type']);
        $this->assertNotSame('submitted', $note->status, 'the eTIMS stub must never claim a credit note was sent');
        $this->assertSame(1, PrintJob::where('order_id', $o)->where('kind', 'return_receipt')->count());
    }

    public function test_a_credit_note_is_queued_once_per_refund(): void
    {
        $this->enableFiscal();
        $o = $this->closedPaid();
        $refund = Refund::create(['payment_id' => \App\Models\Payment::where('order_id', $o)->value('id'), 'order_id' => $o, 'plugin_id' => 'cash', 'method' => 'cash', 'amount' => 1, 'reason' => 'test', 'status' => 'succeeded', 'manual' => false, 'staff_id' => 1]);
        $fiscal = app(\App\Services\Fiscal\FiscalService::class);
        $fiscal->enqueueCreditNote($refund);
        $fiscal->enqueueCreditNote($refund);
        $this->assertSame(1, FiscalReceipt::where('refund_id', $refund->id)->count());
    }

    public function test_no_credit_note_without_a_fiscal_plugin(): void
    {
        $o = $this->closedPaid();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('c', true)])->postJson("/api/orders/$o/closed/delete", ['reason' => 'Guest returned it', 'comment' => 'Wrong dish'])->assertOk();
        $this->assertSame(0, FiscalReceipt::where('kind', 'credit_note')->count());
        $this->assertSame(1, PrintJob::where('order_id', $o)->where('kind', 'return_receipt')->count());
    }
}
