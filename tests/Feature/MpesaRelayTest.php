<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** M-Pesa through the Back Office: trusted callbacks, early callbacks, STK found at the Back Office, and guests paying the paybill (C2B). */
class MpesaRelayTest extends PosApiTestCase
{
    private function sent(string $as = 'Kerry'): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        return $o;
    }

    private function pay(int $o, array $body, string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson("/api/orders/$o/payments", $body);
    }

    private function enable(string $id, array $settings = []): void
    {
        $m = app(PluginManager::class);
        $row = Plugin::findOrFail($id);
        $m->configure($row, $settings);
        $m->setEnabled($row->refresh(), true);
        Cache::flush();
    }

    private function linked(): void
    {
        config(['pos.sync.url' => 'https://bo.example', 'pos.sync.token' => 'site-token']);
    }

    private function daraja(): void
    {
        $this->enable('mpesa-daraja', ['environment' => 'sandbox', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'shortcode' => '174379', 'passkey' => 'pk', 'transaction_type' => 'CustomerPayBillOnline']);
    }

    private function stkCallback(string $crid, array $extra = []): array
    {
        return ['Body' => ['stkCallback' => ['CheckoutRequestID' => $crid, 'ResultCode' => 0, 'CallbackMetadata' => ['Item' => $extra + [['Name' => 'Amount', 'Value' => 6], ['Name' => 'MpesaReceiptNumber', 'Value' => 'RCP77']]]]]];
    }

    public function test_a_matching_callback_settles_without_asking_safaricom_and_credits_the_cashier(): void
    {
        $this->daraja();
        $this->fakeHttp(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_A'])]);
        $o = $this->sent();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->assertStatus(201)->json('payment.id');
        $token = Plugin::find('mpesa-daraja')->config()['webhook_token'];
        $this->postJson("/api/webhooks/payments/mpesa-daraja/$token", $this->stkCallback('ws_A'))->assertOk();
        $p = Payment::find($pid);
        $this->assertSame('succeeded', $p->status);
        $this->assertSame('RCP77', $p->receipt);
        $this->assertSame('closed', Order::find($o)->status);
        $this->assertNotNull(Order::find($o)->closed_by_staff_id, 'the cashier who started it closes the sale');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'stkpushquery'));
    }

    public function test_a_callback_with_the_wrong_amount_is_not_believed_without_a_check(): void
    {
        $this->daraja();
        $this->fakeHttp(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_B']),
            '*stkpushquery/v1/query' => Http::response(['error' => 'being processed'], 500)]);
        $o = $this->sent();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->json('payment.id');
        $token = Plugin::find('mpesa-daraja')->config()['webhook_token'];
        $this->postJson("/api/webhooks/payments/mpesa-daraja/$token", $this->stkCallback('ws_B', [['Name' => 'Amount', 'Value' => 1], ['Name' => 'MpesaReceiptNumber', 'Value' => 'RCP78']]))->assertOk();
        $this->assertSame('pending', Payment::find($pid)->status);
    }

    public function test_a_callback_that_arrives_before_the_reference_is_saved_is_applied_afterwards(): void
    {
        $this->daraja();
        $this->enable('mpesa-daraja', ['environment' => 'sandbox', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'shortcode' => '174379', 'passkey' => 'pk', 'transaction_type' => 'CustomerPayBillOnline']);
        $token = Plugin::find('mpesa-daraja')->config()['webhook_token'];
        // The provider's callback lands first (no payment carries ws_EARLY yet) …
        $this->postJson("/api/webhooks/payments/mpesa-daraja/$token", $this->stkCallback('ws_EARLY'))->assertOk();
        // … and Safaricom's answer to our request, carrying the same id, arrives after.
        $this->fakeHttp(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_EARLY'])]);
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->assertStatus(201);
        $this->assertSame('succeeded', Payment::find($r->json('payment.id'))->status);
        $this->assertSame('closed', Order::find($o)->status);
    }

    public function test_when_linked_the_stk_result_is_sent_to_the_back_office_and_found_there(): void
    {
        $this->linked();
        $this->daraja();
        $this->fakeHttp([
            'bo.example/api/v1/mpesa/relay' => Http::response(['ok' => true, 'enabled' => true, 'shortcode' => '174379', 'environment' => 'sandbox', 'stk_url' => 'https://bo.example/api/hooks/pay/SECRET/stk']),
            '*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_BO']),
            'bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transaction' => ['trans_id' => 'RCPBO', 'kind' => 'stk', 'status' => 'received', 'amount_cents' => 600, 'order_ref' => null]]),
            'bo.example/api/v1/mpesa/claim' => Http::response(['ok' => true, 'transaction' => ['status' => 'claimed']]),
        ]);
        $o = $this->sent();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->assertStatus(201)->json('payment.id');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'stkpush/v1/processrequest') && $r['CallBackURL'] === 'https://bo.example/api/hooks/pay/SECRET/stk');
        $this->signIn('Kerry')->getJson("/api/payments/$pid")->assertOk()->assertJsonPath('payment.status', 'succeeded')->assertJsonPath('payment.receipt', 'RCPBO');
        $this->assertSame('closed', Order::find($o)->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'mpesa/claim') && $r['trans_id'] === 'RCPBO' && $r['order_ref'] === (string) $o);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'stkpushquery'));
    }

    // ------------------------------------------------------------ C2B

    private function relayFake(array $more = []): void
    {
        $this->fakeHttp($more + ['bo.example/api/v1/mpesa/relay' => Http::response(['ok' => true, 'enabled' => true, 'shortcode' => '174379', 'environment' => 'sandbox', 'stk_url' => 'x'])]);
    }

    public function test_c2b_needs_the_back_office(): void
    {
        $this->enable('mpesa-c2b');
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'mpesa-c2b']);
        $this->assertSame('failed', $r->json('payment.status'));
        $this->assertStringContainsString('Back Office', $r->json('payment.message'));
    }

    public function test_c2b_shows_the_account_number_then_settles_when_the_money_arrives(): void
    {
        $this->linked();
        $this->enable('mpesa-c2b');
        $o = $this->sent();
        $this->relayFake();
        $r = $this->pay($o, ['plugin_id' => 'mpesa-c2b'])->assertStatus(201);
        $pid = $r->json('payment.id');
        $this->assertSame('pending', $r->json('payment.status'));
        $this->assertSame('P'.$pid, $r->json('payment.reference'));
        $this->assertStringContainsString('174379', $r->json('payment.message'));
        $this->assertStringContainsString('P'.$pid, $r->json('payment.message'));

        $this->relayFake(['bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transactions' => []])]);
        $this->signIn('Kerry')->getJson("/api/payments/$pid")->assertJsonPath('payment.status', 'pending');

        Cache::flush();
        $this->relayFake(['bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transactions' => [['trans_id' => 'QK1', 'status' => 'received', 'amount_cents' => 600]]]),
            'bo.example/api/v1/mpesa/claim' => Http::response(['ok' => true, 'transaction' => ['status' => 'claimed']])]);
        $this->travel(5)->seconds();
        $this->signIn('Kerry')->getJson("/api/payments/$pid")->assertJsonPath('payment.status', 'succeeded')->assertJsonPath('closed', true);
        $this->assertSame('QK1', Payment::find($pid)->receipt);
    }

    public function test_c2b_by_code_and_an_underpayment_settles_only_what_arrived(): void
    {
        $this->linked();
        $this->enable('mpesa-c2b');
        $o = $this->sent();
        $this->relayFake(['bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transaction' => ['trans_id' => 'QK2', 'status' => 'received', 'amount_cents' => 400]]),
            'bo.example/api/v1/mpesa/claim' => Http::response(['ok' => true, 'transaction' => ['status' => 'claimed']])]);
        $r = $this->pay($o, ['plugin_id' => 'mpesa-c2b', 'fields' => ['code' => 'qk2']])->assertStatus(201);
        $this->assertSame('succeeded', $r->json('payment.status'));
        $this->assertSame('4.00', $r->json('payment.amount'), 'counts for what arrived');
        $this->assertFalse($r->json('closed'));
        $this->assertSame('2.00', $r->json('summary.balance'));
    }

    public function test_c2b_overpayment_settles_the_bill_and_is_flagged(): void
    {
        $this->linked();
        $this->enable('mpesa-c2b');
        $o = $this->sent();
        $this->relayFake(['bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transaction' => ['trans_id' => 'QK3', 'status' => 'received', 'amount_cents' => 1000]]),
            'bo.example/api/v1/mpesa/claim' => Http::response(['ok' => true, 'transaction' => ['status' => 'claimed']])]);
        $r = $this->pay($o, ['plugin_id' => 'mpesa-c2b', 'fields' => ['code' => 'QK3']])->assertStatus(201);
        $this->assertTrue($r->json('closed'));
        $this->assertStringContainsString('too much', $r->json('payment.message'));
        $this->assertSame('4.00', Payment::find($r->json('payment.id'))->meta['overpaid']);
    }

    public function test_a_code_used_for_another_bill_does_not_pay_this_one(): void
    {
        $this->linked();
        $this->enable('mpesa-c2b');
        $o = $this->sent();
        $this->relayFake(['bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transaction' => ['trans_id' => 'QK4', 'status' => 'claimed', 'amount_cents' => 600, 'order_ref' => '9999']])]);
        $r = $this->pay($o, ['plugin_id' => 'mpesa-c2b', 'fields' => ['code' => 'QK4']])->assertStatus(201);
        $this->assertSame('pending', $r->json('payment.status'));
        $this->assertStringContainsString('another bill', $r->json('payment.message'));
        $this->assertSame('open', Order::find($o)->status);
    }

    public function test_the_cashier_can_enter_the_code_while_waiting(): void
    {
        $this->linked();
        $this->enable('mpesa-c2b');
        $o = $this->sent();
        $this->relayFake();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-c2b'])->json('payment.id');
        $this->relayFake(['bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transaction' => ['trans_id' => 'QK5', 'status' => 'received', 'amount_cents' => 600]]),
            'bo.example/api/v1/mpesa/claim' => Http::response(['ok' => true, 'transaction' => ['status' => 'claimed']])]);
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson("/api/payments/$pid/code", ['code' => 'QK5'])->assertOk()->assertJsonPath('payment.status', 'succeeded')->assertJsonPath('closed', true);
    }

    public function test_a_code_is_refused_by_plugins_that_do_not_take_one(): void
    {
        $this->daraja();
        $this->fakeHttp(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_C'])]);
        $o = $this->sent();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->json('payment.id');
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson("/api/payments/$pid/code", ['code' => 'QK5'])->assertStatus(422);
    }

    // ------------------------------------------------------------ report

    public function test_the_mpesa_report_lists_attempts_with_receipts_and_totals(): void
    {
        $this->daraja();
        $this->fakeHttp(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*stkpush/v1/processrequest' => Http::sequence()->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_R1'])->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_R2'])]);
        $o = $this->sent();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->json('payment.id');
        $token = Plugin::find('mpesa-daraja')->config()['webhook_token'];
        $this->postJson("/api/webhooks/payments/mpesa-daraja/$token", $this->stkCallback('ws_R1'))->assertOk();
        $r = $this->signIn('Kerry')->getJson('/api/reports/run/mpesa?scope=today')->assertOk()->json('report');
        $this->assertFalse($r['empty']);
        $this->assertSame(6.0, (float) $r['kpis'][0]['value']);
        $row = $r['tables'][0]['rows'][0];
        $this->assertSame('RCP77', $row['receipt']);
        $this->assertSame('STK push', $row['how']);
        $this->assertSame('Paid', $row['status']);
        $this->assertNotNull($pid);
    }

    // ------------------------------------------------------------ QR

    private function qrRelay(array $more = []): void
    {
        $this->fakeHttp($more + ['bo.example/api/v1/mpesa/relay' => Http::response(['ok' => true, 'enabled' => true, 'shortcode' => '174379', 'environment' => 'sandbox', 'stk_url' => 'x', 'qr_enabled' => true])]);
    }

    public function test_qr_shows_the_code_on_the_waiting_payment_and_settles_by_amount(): void
    {
        $this->linked();
        $this->enable('mpesa-qr');
        $o = $this->sent();
        $this->qrRelay(['bo.example/api/v1/mpesa/qr' => Http::response(['ok' => true, 'image' => 'iVBORw0KGgo=', 'ref' => 'P1'])]);
        $r = $this->pay($o, ['plugin_id' => 'mpesa-qr'])->assertStatus(201);
        $pid = $r->json('payment.id');
        $this->assertSame('pending', $r->json('payment.status'));
        $this->assertSame('data:image/png;base64,iVBORw0KGgo=', $r->json('payment.qr'));
        Http::assertSent(fn ($q) => str_contains($q->url(), 'mpesa/qr') && $q['amount_cents'] === 600 && $q['ref'] === 'P'.$pid);

        // nothing yet
        Cache::flush();
        $this->qrRelay(['bo.example/api/v1/mpesa/lookup*' => Http::response(['ok' => true, 'transactions' => []])]);
        $this->signIn('Kerry')->getJson("/api/payments/$pid")->assertJsonPath('payment.status', 'pending');

        // the money comes back without a reference: found by amount and time
        Cache::flush();
        $this->qrRelay(['bo.example/api/v1/mpesa/lookup*' => Http::sequence()->push(['ok' => true, 'transactions' => []])->push(['ok' => true, 'transactions' => [['trans_id' => 'QQ1', 'status' => 'received', 'amount_cents' => 600, 'bill_ref' => null]]]),
            'bo.example/api/v1/mpesa/claim' => Http::response(['ok' => true, 'transaction' => ['status' => 'claimed']])]);
        $this->travel(5)->seconds();
        $res = $this->signIn('Kerry')->getJson("/api/payments/$pid")->assertJsonPath('payment.status', 'succeeded')->assertJsonPath('closed', true);
        $this->assertNull($res->json('payment.qr'));
        $this->assertSame('QQ1', Payment::find($pid)->receipt);
        $this->assertArrayNotHasKey('qr_image', (array) Payment::find($pid)->meta);
    }

    public function test_qr_does_not_guess_when_two_payments_of_that_amount_arrived(): void
    {
        $this->linked();
        $this->enable('mpesa-qr');
        $o = $this->sent();
        $this->qrRelay(['bo.example/api/v1/mpesa/qr' => Http::response(['ok' => true, 'image' => 'AAAA', 'ref' => 'P1'])]);
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-qr'])->json('payment.id');
        Cache::flush();
        $two = [['trans_id' => 'A1', 'status' => 'received', 'amount_cents' => 600], ['trans_id' => 'A2', 'status' => 'received', 'amount_cents' => 600]];
        $this->qrRelay(['bo.example/api/v1/mpesa/lookup*' => Http::sequence()->push(['ok' => true, 'transactions' => []])->push(['ok' => true, 'transactions' => $two])]);
        $this->travel(5)->seconds();
        $r = $this->signIn('Kerry')->getJson("/api/payments/$pid")->assertJsonPath('payment.status', 'pending');
        $this->assertStringContainsString('M-Pesa code', $r->json('payment.message'));
    }

    public function test_qr_is_refused_when_the_back_office_has_it_off_or_cannot_make_it(): void
    {
        $this->linked();
        $this->enable('mpesa-qr');
        $o = $this->sent();
        $this->fakeHttp(['bo.example/api/v1/mpesa/relay' => Http::response(['ok' => true, 'enabled' => true, 'shortcode' => '174379', 'environment' => 'sandbox', 'stk_url' => 'x', 'qr_enabled' => false])]);
        $this->assertStringContainsString('not switched on', $this->pay($o, ['plugin_id' => 'mpesa-qr'])->json('payment.message'));
        Cache::flush();
        $this->qrRelay(['bo.example/api/v1/mpesa/qr' => Http::response(['ok' => false, 'error' => 'Invalid CPI'], 502)]);
        $r = $this->pay($o, ['plugin_id' => 'mpesa-qr']);
        $this->assertSame('failed', $r->json('payment.status'));
        $this->assertStringContainsString('Invalid CPI', $r->json('payment.message'));
    }
}
