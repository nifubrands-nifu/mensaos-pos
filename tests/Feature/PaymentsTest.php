<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Plugins\MpesaDaraja\DarajaProvider;

/** Phase 8: payments through plugins. Provider HTTP is faked; nothing here talks to a real provider. */
class PaymentsTest extends PosApiTestCase
{
    private function tab(string $as = 'Kerry'): int
    {
        return $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
    }

    private function rev(int $o): int
    {
        return Order::findOrFail($o)->revision;
    }

    /** A sent order of one lemon cake (6.00). */
    private function sent(string $as = 'Kerry'): int
    {
        $o = $this->tab($as);
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $this->rev($o)])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => $this->rev($o)])->assertOk();

        return $o;
    }

    private function pay(int $o, array $body, string $as = 'Kerry', ?string $key = null)
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => $key ?? uniqid('k', true)])->postJson("/api/orders/$o/payments", $body);
    }

    private function enable(string $id, array $settings): void
    {
        $m = app(PluginManager::class);
        $row = Plugin::findOrFail($id);
        $m->configure($row, $settings);
        $m->setEnabled($row->refresh(), true);
        Cache::flush();
    }

    // ------------------------------------------------------------ cash

    public function test_the_seeder_installs_all_plugins_and_enables_only_cash(): void
    {
        $this->assertSame(['airtel-money', 'cash', 'etims-vscu', 'mensaos-loyalty', 'mensaos-wallet', 'mpesa-c2b', 'mpesa-daraja', 'mpesa-qr', 'pesapal', 'zkteco-adms'], Plugin::orderBy('id')->pluck('id')->all());
        $this->assertSame(['cash'], Plugin::where('enabled', true)->pluck('id')->all());
    }

    public function test_cash_pays_the_balance_closes_the_order_and_returns_change(): void
    {
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'cash', 'fields' => ['tendered' => 10]])->assertStatus(201);

        $this->assertSame('succeeded', $r->json('payment.status'));
        $this->assertSame('4.00', $r->json('payment.change'));
        $this->assertTrue($r->json('closed'));
        $this->assertSame('closed', Order::find($o)->status);
    }

    public function test_cash_short_of_the_amount_fails_and_leaves_the_order_open(): void
    {
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'cash', 'fields' => ['tendered' => 2]]);
        $this->assertSame('failed', $r->json('payment.status'));
        $this->assertSame('open', Order::find($o)->status);
    }

    public function test_part_payments_add_up_and_the_order_closes_on_the_last_one(): void
    {
        $o = $this->sent();
        $a = $this->pay($o, ['plugin_id' => 'cash', 'amount' => 2.5])->assertStatus(201);
        $this->assertFalse($a->json('closed'));
        $this->assertSame('3.50', $a->json('summary.balance'));
        $b = $this->pay($o, ['plugin_id' => 'cash', 'amount' => 3.5])->assertStatus(201);
        $this->assertTrue($b->json('closed'));
    }

    public function test_the_same_idempotency_key_never_charges_twice(): void
    {
        $o = $this->sent();
        $this->pay($o, ['plugin_id' => 'cash', 'amount' => 2], 'Kerry', 'same-key')->assertStatus(201);
        $this->pay($o, ['plugin_id' => 'cash', 'amount' => 2], 'Kerry', 'same-key')->assertStatus(201)->assertHeader('Idempotent-Replay', 'true');   // a replay answers exactly what the first call did
        $this->assertSame(1, Payment::where('order_id', $o)->count());
    }

    public function test_amount_rules(): void
    {
        $o = $this->sent();
        $this->pay($o, ['plugin_id' => 'cash', 'amount' => 99])->assertStatus(422)->assertJsonPath('code', 'AMOUNT_EXCEEDS_BALANCE');
        $this->pay($o, ['plugin_id' => 'nope'])->assertStatus(404);
    }

    public function test_unsent_items_block_payment(): void
    {
        $o = $this->tab();
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $this->rev($o)])->assertOk();
        $this->pay($o, ['plugin_id' => 'cash'])->assertStatus(409)->assertJsonPath('code', 'UNSENT_ITEMS');
    }

    public function test_a_server_cannot_take_payment_on_another_servers_order(): void
    {
        $o = $this->sent('Kerry');
        $this->pay($o, ['plugin_id' => 'cash'], 'James')->assertStatus(403);
    }

    public function test_a_server_can_take_payment_on_their_own_order(): void
    {
        $o = $this->sent('James');
        $this->pay($o, ['plugin_id' => 'cash'], 'James')->assertStatus(201)->assertJsonPath('closed', true);
    }

    // ------------------------------------------------------------ M-Pesa (Daraja), faked

    private function daraja(): void
    {
        $this->enable('mpesa-daraja', [
            'environment' => 'sandbox', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'shortcode' => '174379', 'passkey' => 'pk',
            'transaction_type' => 'CustomerPayBillOnline',
        ]);
    }

    public function test_phone_numbers_are_normalised(): void
    {
        $this->assertSame('254712345678', DarajaProvider::normalizePhone('0712 345 678'));
        $this->assertSame('254112345678', DarajaProvider::normalizePhone('+254 112 345 678'));
        $this->assertNull(DarajaProvider::normalizePhone('12345'));
    }

    public function test_mpesa_waits_blocks_edits_then_settles_through_a_verified_callback(): void
    {
        $this->daraja();
        Http::fake([
            '*oauth/v1/generate*' => Http::response(['access_token' => 'tok']),
            '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_1']),
            '*stkpushquery/v1/query' => Http::response(['ResultCode' => '0', 'ResultDesc' => 'ok']),
        ]);
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->assertStatus(201);
        $this->assertSame('pending', $r->json('payment.status'));
        $pid = $r->json('payment.id');

        // Order is frozen while the guest decides.
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => $this->rev($o)])
            ->assertStatus(409)->assertJsonPath('code', 'PAYMENT_PENDING');
        $this->pay($o, ['plugin_id' => 'cash'])->assertStatus(409)->assertJsonPath('code', 'PAYMENT_PENDING');

        // Wrong token is ignored, right token settles (after status() confirms).
        $token = Plugin::find('mpesa-daraja')->config()['webhook_token'];
        $cb = ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'ws_CO_1', 'ResultCode' => 0, 'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'RCP123']]]]]];
        $this->postJson("/api/webhooks/payments/mpesa-daraja/wrong", $cb)->assertOk();
        $this->assertSame('pending', Payment::find($pid)->status);
        $this->postJson("/api/webhooks/payments/mpesa-daraja/$token", $cb)->assertOk();
        $this->assertSame('succeeded', Payment::find($pid)->status);
        $this->assertSame('closed', Order::find($o)->status);
    }

    public function test_mpesa_failure_from_the_callback_frees_the_order(): void
    {
        $this->daraja();
        Http::fake([
            '*oauth/v1/generate*' => Http::response(['access_token' => 'tok']),
            '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_2']),
        ]);
        $o = $this->sent();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->json('payment.id');
        $token = Plugin::find('mpesa-daraja')->config()['webhook_token'];
        $this->postJson("/api/webhooks/payments/mpesa-daraja/$token", ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'ws_CO_2', 'ResultCode' => 1032, 'ResultDesc' => 'x']]])->assertOk();
        $this->assertSame('failed', Payment::find($pid)->status);
        $this->assertSame('open', Order::find($o)->status);
        $this->pay($o, ['plugin_id' => 'cash'])->assertStatus(201);
    }

    public function test_mpesa_takes_whole_amounts_only_and_rejects_a_bad_number(): void
    {
        $this->daraja();
        Http::fake(['*' => Http::response(['access_token' => 't'])]);
        $o = $this->sent();
        $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'amount' => 2.5, 'fields' => ['phone' => '0712345678']])->assertStatus(422)->assertJsonPath('code', 'AMOUNT_NOT_WHOLE');
        $r = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '123']]);
        $this->assertSame('failed', $r->json('payment.status'));
    }

    public function test_a_waiting_payment_can_be_cancelled_by_a_manager_but_a_late_success_is_flagged(): void
    {
        $this->daraja();
        Http::fake([
            '*oauth/v1/generate*' => Http::response(['access_token' => 'tok']),
            '*stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_3']),
            '*stkpushquery/v1/query' => Http::response(['ResultCode' => '0']),
        ]);
        $o = $this->sent();
        $pid = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']])->json('payment.id');
        $this->signIn('Kerry')->postJson("/api/payments/$pid/cancel")->assertOk()->assertJsonPath('payment.status', 'cancelled');

        $token = Plugin::find('mpesa-daraja')->config()['webhook_token'];
        $this->postJson("/api/webhooks/payments/mpesa-daraja/$token", ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'ws_CO_3', 'ResultCode' => 0]]])->assertOk();
        $this->assertDatabaseHas('audit_log', ['event_type' => 'payment_late_success']);
    }

    // ------------------------------------------------------------ Pesapal and Airtel, faked

    public function test_pesapal_returns_a_link_and_settles_on_ipn(): void
    {
        $this->enable('pesapal', ['environment' => 'sandbox', 'consumer_key' => 'a', 'consumer_secret' => 'b', 'ipn_id' => 'ipn-1']);
        Http::fake([
            '*Auth/RequestToken' => Http::response(['token' => 't']),
            '*SubmitOrderRequest' => Http::response(['order_tracking_id' => 'trk-1', 'redirect_url' => 'https://pay.example/x']),
            '*GetTransactionStatusByOrderTrackingId*' => Http::response(['payment_status_description' => 'Completed', 'status_code' => 1, 'confirmation_code' => 'CONF']),
        ]);
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'pesapal'])->assertStatus(201);
        $this->assertSame('pending', $r->json('payment.status'));
        $this->assertSame('https://pay.example/x', $r->json('payment.action.url'));

        $token = Plugin::find('pesapal')->config()['webhook_token'];
        $this->getJson("/api/webhooks/payments/pesapal/$token?OrderTrackingId=trk-1&OrderNotificationType=IPNCHANGE")->assertOk();
        $this->assertSame('succeeded', Payment::find($r->json('payment.id'))->status);
    }

    public function test_airtel_charge_and_status(): void
    {
        $this->enable('airtel-money', ['environment' => 'sandbox', 'client_id' => 'a', 'client_secret' => 'b', 'country' => 'KE', 'currency' => 'KES', 'dial_code' => '254']);
        Http::fake([
            '*auth/oauth2/token' => Http::response(['access_token' => 't']),
            '*merchant/v2/payments*' => Http::response(['status' => ['success' => true]]),
            '*standard/v1/payments/*' => Http::response(['data' => ['transaction' => ['status' => 'TS', 'airtel_money_id' => 'AM1']]]),
        ]);
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'airtel-money', 'fields' => ['phone' => '0733123456']])->assertStatus(201);
        $this->assertSame('pending', $r->json('payment.status'));
        $got = $this->signIn('Kerry')->getJson('/api/payments/'.$r->json('payment.id'))->assertOk();
        $this->assertSame('succeeded', $got->json('payment.status'));
        $this->assertTrue($got->json('closed'));
    }

    // ------------------------------------------------------------ plugin management

    public function test_enabling_needs_settings_secrets_are_never_returned_and_blank_keeps_them(): void
    {
        $this->signIn('Kerry')->postJson('/api/plugins/mpesa-daraja/enable', ['enabled' => true])->assertStatus(422)->assertJsonPath('code', 'PLUGIN_NOT_CONFIGURED');
        $this->signIn('Kerry')->postJson('/api/plugins/mpesa-daraja/configure', ['settings' => ['consumer_key' => 'SECRETKEY', 'consumer_secret' => 's', 'shortcode' => '1', 'passkey' => 'p']])->assertOk();
        $body = $this->signIn('Kerry')->getJson('/api/plugins')->assertOk()->getContent();
        $this->assertStringNotContainsString('SECRETKEY', $body);
        $this->signIn('Kerry')->postJson('/api/plugins/mpesa-daraja/configure', ['settings' => ['consumer_key' => '', 'shortcode' => '2']])->assertOk();
        $cfg = Plugin::find('mpesa-daraja')->config();
        $this->assertSame('SECRETKEY', $cfg['consumer_key']);
        $this->assertSame('2', $cfg['shortcode']);
    }

    public function test_only_managers_manage_plugins(): void
    {
        $this->signIn('James')->getJson('/api/plugins')->assertStatus(403);
    }

    public function test_a_provider_that_crashes_is_contained_and_marks_the_plugin_unhealthy(): void
    {
        $this->daraja();
        Http::fake(fn () => throw new \RuntimeException('boom'));
        $o = $this->sent();
        $r = $this->pay($o, ['plugin_id' => 'mpesa-daraja', 'fields' => ['phone' => '0712345678']]);
        $this->assertContains($r->json('payment.status'), ['failed']);
        $this->assertSame('open', Order::find($o)->status);
        $this->assertSame('error', Plugin::find('mpesa-daraja')->health);
    }
}
