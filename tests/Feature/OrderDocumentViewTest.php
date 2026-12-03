<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\PrintJob;

/** Bills, receipts and KOTs can be read on screen, with or without a printer attached. */
class OrderDocumentViewTest extends PosApiTestCase
{
    private function paidOrder(): int
    {
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $rev = fn () => Order::findOrFail($o)->revision;
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $rev()])->assertOk();
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => $rev()])->assertOk();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash'])->assertStatus(201);

        return $o;
    }

    public function test_the_receipt_is_drawn_from_the_order_without_a_printer(): void
    {
        $o = $this->paidOrder();
        $r = $this->signIn('Kerry')->getJson("/api/orders/$o/preview/receipt")->assertOk();
        $this->assertSame('Receipt', $r->json('label'));
        $this->assertStringContainsString('Lemon', (string) $r->json('text'));
    }

    public function test_the_kitchen_order_is_listed_and_readable_and_printing_without_a_printer_is_not_an_error(): void
    {
        $o = $this->paidOrder();
        $docs = $this->signIn('Kerry')->getJson("/api/orders/$o/documents")->assertOk()->json('documents');
        $kot = collect($docs)->firstWhere('kind', 'kitchen');
        $this->assertNotNull($kot, 'firing the order makes a kitchen order');
        $this->signIn('Kerry')->getJson('/api/print-jobs/'.$kot['id'].'/view')->assertOk()->assertJsonPath('label', 'Kitchen order (KOT)');
        $res = $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('d', true)])->postJson("/api/orders/$o/print/receipt")->assertStatus(201);
        $this->assertTrue($res->json('ok'));
        $this->assertSame(1, PrintJob::where('order_id', $o)->where('kind', 'receipt')->count());
    }
}
