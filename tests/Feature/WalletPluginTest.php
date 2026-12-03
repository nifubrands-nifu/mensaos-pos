<?php

namespace Tests\Feature;

use App\Models\OrderLoyalty;
use App\Models\Plugin;
use App\Models\WalletCache;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\PluginManager;
use App\Services\Loyalty\OfflinePass;
use App\Services\Loyalty\WalletDesk;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** The wallet payment plugin: the Back Office decides; offline, the till follows the rules it was last told. Nothing here reaches a real server. */
class WalletPluginTest extends PosApiTestCase
{
    private string $secret = 'c2VjcmV0LXNlY3JldC1zZWNyZXQ';

    private function provider()
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'tok']);
        $m = app(PluginManager::class);
        $row = Plugin::findOrFail('mensaos-wallet');
        $m->configure($row, ['program' => 'DEP']);

        return $m->instance($row->refresh());
    }

    private function req(int $order, string $cents = '10.00', array $fields = [], string $ref = null): PaymentRequest
    {
        return new PaymentRequest(1, $order, $cents, 'KES', $ref ?? 'M'.uniqid(), 'Order '.$order, $fields, 'https://x.test/hook');
    }

    private function cache(array $over = []): WalletCache
    {
        return WalletCache::create($over + ['guest_ref' => 'C-1', 'program' => 'DEP', 'balance_cents' => 5000, 'mode' => 'cached', 'grace_hours' => 24, 'secret' => $this->secret, 'cached_at' => now()]);
    }

    public function test_the_offline_code_is_eight_digits_and_only_fresh_codes_verify(): void
    {
        $now = 1_800_000_000;
        $c = OfflinePass::code($this->secret, $now);
        $this->assertMatchesRegularExpression('/^\d{8}$/', $c);
        $this->assertNotNull(OfflinePass::verify($this->secret, $c, $now + 100));
        $this->assertNull(OfflinePass::verify($this->secret, $c, $now + 3600));
        $this->assertNull(OfflinePass::verify('b3RoZXItc2VjcmV0', $c, $now));
    }

    public function test_online_payment_goes_to_the_back_office_with_the_payment_reference_as_its_edge_id(): void
    {
        Http::fake(['bo.test/api/v1/sync/wallet/pay' => Http::response(['ok' => true, 'balance_cents' => 4000])]);
        $p = $this->provider();
        OrderLoyalty::create(['order_id' => 7, 'guest_ref' => 'C-1']);
        $r = $p->charge($this->req(7, '10.00', [], 'M-ABC'));
        $this->assertSame('succeeded', $r->status);
        Http::assertSent(fn ($q) => $q['edge_id'] === 'M-ABC' && $q['amount_cents'] === 1000 && $q['ref'] === 'C-1' && $q['program'] === 'DEP');
        $this->assertSame(0, DB::table('sync_outbox')->where('type', 'wallet.debit')->count());
    }

    public function test_a_refusal_from_the_back_office_never_falls_back_to_offline(): void
    {
        Http::fake(['bo.test/api/v1/sync/wallet/pay' => Http::response(['ok' => false, 'error' => 'Not enough in the wallet.'], 422)]);
        $p = $this->provider();
        OrderLoyalty::create(['order_id' => 7, 'guest_ref' => 'C-1']);
        $this->cache();
        $r = $p->charge($this->req(7, '10.00', ['offline_code' => OfflinePass::code($this->secret)]));
        $this->assertSame('failed', $r->status);
        $this->assertStringContainsString('Not enough', $r->message);
        $this->assertSame(0, DB::table('sync_outbox')->where('type', 'wallet.debit')->count());
    }

    public function test_offline_payment_needs_the_guests_code_and_is_queued_for_the_back_office(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $p = $this->provider();
        OrderLoyalty::create(['order_id' => 7, 'guest_ref' => 'C-1']);
        $this->cache();
        $bad = $p->charge($this->req(7, '10.00', ['offline_code' => '00000000']));
        $this->assertSame('failed', $bad->status);
        $ok = $p->charge($this->req(7, '10.00', ['offline_code' => OfflinePass::code($this->secret)], 'M-OFF'));
        $this->assertSame('succeeded', $ok->status);
        $e = DB::table('sync_outbox')->where('type', 'wallet.debit')->first();
        $this->assertSame('wallet.debit:M-OFF', $e->event_id);
        $this->assertSame(1000, json_decode($e->payload, true)['amount_cents']);
        $this->assertSame(1000, (int) WalletCache::first()->offline_spent_cents);
    }

    public function test_offline_spending_is_capped_by_the_mode_and_the_known_balance(): void
    {
        $c = $this->cache(['balance_cents' => 1500]);
        $code = OfflinePass::code($this->secret);
        $this->assertFalse(WalletDesk::allowOffline($c, 2000, $code, 1)['ok']);          // cached: cannot go past the balance
        $this->assertTrue(WalletDesk::allowOffline($c, 1500, $code, 1)['ok']);
        $c->update(['mode' => 'fixed', 'max_cents' => 1000]);
        $this->assertTrue(WalletDesk::allowOffline($c->refresh(), 2500, $code, 1)['ok']); // fixed: balance plus the overdraft
        $this->assertFalse(WalletDesk::allowOffline($c, 2600, $code, 1)['ok']);
        $c->update(['mode' => 'unlimited']);
        $this->assertTrue(WalletDesk::allowOffline($c->refresh(), 999999, $code, 1)['ok']);
        $c->update(['mode' => 'none']);
        $this->assertFalse(WalletDesk::allowOffline($c->refresh(), 100, $code, 1)['ok']);
    }

    public function test_a_stale_cache_is_refused_and_a_code_cannot_be_used_twice_for_different_orders(): void
    {
        $c = $this->cache(['cached_at' => now()->subHours(30)]);
        $code = OfflinePass::code($this->secret);
        $this->assertFalse(WalletDesk::allowOffline($c, 100, $code, 1)['ok']);
        $c->update(['cached_at' => now()]);
        $first = WalletDesk::allowOffline($c->refresh(), 100, $code, 1);
        $this->assertTrue($first['ok']);
        $c->update(['last_window' => $first['window'], 'last_order_id' => 1]);
        $this->assertFalse(WalletDesk::allowOffline($c->refresh(), 100, $code, 2)['ok']);
        $this->assertTrue(WalletDesk::allowOffline($c, 100, $code, 1)['ok']);              // the same order may retry
    }

    public function test_a_typed_guest_number_alone_proves_nothing(): void
    {
        Http::fake(['bo.test/*' => Http::response(['ok' => true])]);
        $p = $this->provider();
        $this->cache();
        $r = $p->charge($this->req(9, '5.00', ['guest_number' => 'C-1']));
        $this->assertSame('failed', $r->status);
        Http::assertNothingSent();
    }

    public function test_remembering_a_guest_keeps_what_is_still_waiting_to_sync_and_never_returns_the_secret_to_the_screen(): void
    {
        DB::table('sync_outbox')->insert(['event_id' => 'wallet.debit:Z', 'type' => 'wallet.debit', 'occurred_at' => now(), 'payload' => json_encode(['ref' => 'C-1', 'program' => 'DEP', 'amount_cents' => 700]), 'created_at' => now()]);
        $card = ['ref' => 'C-1', 'wallets' => [['program' => 'DEP', 'name' => 'Deposit', 'balance_cents' => 3000, 'currency' => 'KES', 'offline' => ['mode' => 'cached', 'grace_hours' => 12, 'secret' => $this->secret]]]];
        WalletDesk::remember('C-1', $card['wallets']);
        $this->assertSame(700, (int) WalletCache::first()->offline_spent_cents);
        $this->assertSame($this->secret, WalletCache::first()->secret);
        $this->assertArrayNotHasKey('secret', \App\Services\Loyalty\LoyaltyDesk::safeCard($card)['wallets'][0]['offline']);
        $this->assertStringNotContainsString($this->secret, (string) DB::table('wallet_cache')->value('secret'));   // encrypted at rest
    }
}
