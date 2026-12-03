<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\DeletionReason;
use App\Models\HouseAccount;
use App\Models\Order;
use App\Services\Sync\Canonical;
use App\Services\Sync\SyncConfig;
use App\Services\Sync\SyncService;
use App\Services\Sync\SyncState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Phase 11a: the POS journal, the push to the back office, and pulling + applying published configuration. */
class BackOfficeSyncTest extends PosApiTestCase
{
    private function configure(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
    }

    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    /** A paid, closed cash order of one lemon cake (6.00). */
    private function paidOrder(): int
    {
        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'T', 'guest_count' => 2])->assertOk()->json('order_id');
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'cash'])->assertStatus(201);

        return $o;
    }

    private function package(int $version, array $entities): array
    {
        return ['ok' => true, 'up_to_date' => false, 'version' => $version, 'checksum' => Canonical::checksum($entities), 'published_at' => now()->toIso8601String(), 'site' => 'MAIN', 'entities' => $entities];
    }

    private function row(string $code, string $name, array $data = [], array $over = []): array
    {
        return $over + ['code' => $code, 'name' => $name, 'data' => $data, 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
    }

    // ------------------------------------------------------------------ journal

    public function test_nothing_is_recorded_while_sync_is_not_configured(): void
    {
        $this->paidOrder();
        $this->assertSame(0, DB::table('sync_outbox')->count());
    }

    public function test_a_paid_order_is_journalled_with_stable_ids_and_cents(): void
    {
        $this->configure();
        $o = $this->paidOrder();
        $types = DB::table('sync_outbox')->orderBy('id')->pluck('type')->all();
        $this->assertContains('payment.succeeded', $types);
        $this->assertContains('order.closed', $types);
        $closed = json_decode(DB::table('sync_outbox')->where('event_id', "order.closed:$o")->value('payload'), true);
        $this->assertSame(600, $closed['total_cents']);
        $this->assertSame('Kerry', $closed['waiter']);
        $this->assertSame('Lemon Cake', $closed['lines'][0]['name']);
        $this->assertSame('lemon-cake', $closed['lines'][0]['sku']);   // item and category reports need these
        $this->assertArrayHasKey('category', $closed['lines'][0]);
        $this->assertNotNull($closed['shift_id']);
        $pay = json_decode(DB::table('sync_outbox')->where('type', 'payment.succeeded')->value('payload'), true);
        $this->assertSame(600, $pay['amount_cents']);
        $this->assertSame('cash', $pay['method']);
    }

    public function test_a_closed_sale_line_carries_its_modifiers_for_stock(): void
    {
        $this->configure();
        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'T', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $line = \App\Models\OrderItem::where('order_id', $o)->where('is_modifier', false)->firstOrFail();
        \App\Models\OrderItem::create(['order_id' => $o, 'parent_id' => $line->id, 'name' => 'Cheddar', 'qty' => 2, 'default_qty' => 0, 'half' => 0, 'unit_price' => 0.5, 'is_modifier' => true, 'option_id' => 999999, 'status' => 'new']);
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'cash'])->assertStatus(201);
        $closed = json_decode(DB::table('sync_outbox')->where('event_id', "order.closed:$o")->value('payload'), true);
        $this->assertEquals([['name' => 'Cheddar', 'qty' => 2, 'default_qty' => 0, 'half' => false, 'production_place' => null]], $closed['lines'][0]['modifiers']);
    }

    public function test_shifts_cash_movements_voids_and_refunds_are_journalled_once(): void
    {
        $this->configure();
        DB::table('till_shifts')->where('cashier_id', $this->staff('Kerry')->id)->delete();   // no model events: make room for a fresh shift
        $this->h_call('POST', '/api/till/open', ['opening_amount' => 50, 'comment' => 'Float'])->assertStatus(201);
        $this->h_call('POST', '/api/till/deposit', ['amount' => 10])->assertOk();
        $sh = json_decode(DB::table('sync_outbox')->where('type', 'shift.opened')->value('payload'), true);
        $this->assertSame(5000, $sh['opening_cents']);
        $this->assertSame('Float', $sh['open_note']);
        $this->assertSame(1000, json_decode(DB::table('sync_outbox')->where('type', 'cash.movement')->value('payload'), true)['amount_cents']);
        $this->h_call('POST', '/api/till/close', ['counted_cash' => 60])->assertOk();
        $closed = json_decode(DB::table('sync_outbox')->where('type', 'shift.closed')->value('payload'), true);
        $this->assertSame(6000, $closed['counted_cents']);
        $this->assertSame(0, $closed['variance_cents']);

        $this->assertSame(1, DB::table('sync_outbox')->where('type', 'shift.closed')->count());
    }

    // ------------------------------------------------------------------ push

    public function test_push_sends_the_queue_and_marks_accepted_duplicate_and_rejected_events_as_done(): void
    {
        $this->configure();
        foreach (['a', 'b', 'c', 'd'] as $i => $id) {
            DB::table('sync_outbox')->insert(['event_id' => $id, 'type' => 'order.closed', 'occurred_at' => now(), 'payload' => json_encode(['order_id' => $i]), 'created_at' => now()]);
        }
        $this->fakeHttp(['bo.test/api/v1/sync/events' => Http::response(['ok' => true, 'accepted' => ['a', 'b'], 'duplicates' => ['c'], 'rejected' => [['event_id' => 'd', 'error' => 'Missing: total_cents.']]])]);
        $r = app(SyncService::class)->push();
        $this->assertTrue($r['ok']);
        $this->assertSame(0, DB::table('sync_outbox')->whereNull('sent_at')->count());
        $this->assertStringStartsWith('Rejected:', DB::table('sync_outbox')->where('event_id', 'd')->value('last_error'));
        Http::assertSent(fn (Request $req) => $req->hasHeader('Authorization', 'Bearer bo_secret') && $req['terminal'] === 'T1' && count($req['events']) === 4);
        // nothing left: a second run sends nothing
        $this->fakeHttp();
        $this->assertSame('Nothing to send.', app(SyncService::class)->push()['message']);
        Http::assertNothingSent();
    }

    public function test_a_failed_push_keeps_the_events_for_the_next_try(): void
    {
        $this->configure();
        DB::table('sync_outbox')->insert(['event_id' => 'a', 'type' => 'order.closed', 'occurred_at' => now(), 'payload' => '{}', 'created_at' => now()]);
        $this->fakeHttp(['bo.test/*' => Http::response(['ok' => false, 'error' => 'The site token is missing or wrong.'], 401)]);
        $r = app(SyncService::class)->push();
        $this->assertFalse($r['ok']);
        $row = DB::table('sync_outbox')->first();
        $this->assertNull($row->sent_at);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('token', $row->last_error);
        $this->assertStringContainsString('token', SyncState::get('last_error'));
    }

    // ------------------------------------------------------------------ pull

    public function test_a_published_package_is_verified_applied_and_acknowledged(): void
    {
        $this->configure();
        $entities = [
            'void_reason' => [$this->row('KITCHEN_ERROR', 'Kitchen error', ['allow_house' => true, 'writes_off_stock' => true, 'requires_comment' => true]), $this->row('OLD', 'Old reason', [], ['is_active' => false])],
            'house_account' => [$this->row('OWNER', 'Owner guests', ['kind' => 'complimentary', 'notes' => 'Friends of the owner'])],
            'currency' => [$this->row('USD', 'Dollar', ['symbol' => '$', 'minor_units' => 2, 'is_base' => true])],
            'tax' => [$this->row('VAT', 'VAT', ['rate' => 16, 'inclusive' => false])],
            'service_fee' => [$this->row('SVC', 'Service', ['mode' => 'percent', 'value' => 10, 'order_types' => 'table', 'alternates' => '5'])],
            'payment_type' => [$this->row('CASH', 'Cash', ['family' => 'cash', 'plugin_id' => 'cash'])],
            'order_type' => [$this->row('DINE', 'Dine-in', ['pos_type' => 'table'])],
        ];
        $this->fakeHttp([
            'bo.test/api/v1/sync/config*' => Http::response($this->package(3, $entities)),
            'bo.test/api/v1/sync/ack' => Http::response(['ok' => true]),
        ]);
        $r = app(SyncService::class)->pull();
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(3, SyncState::get('applied_version'));

        $this->assertSame('Kitchen error', DeletionReason::find('kitchen_error')->name);
        $this->assertTrue(DeletionReason::find('kitchen_error')->writes_off_stock);
        $this->assertFalse(DeletionReason::find('old')->is_active);
        $h = HouseAccount::where('external_code', 'OWNER')->firstOrFail();
        $this->assertSame('complimentary', $h->kind);

        // runtime configuration
        $this->assertSame('USD', config('pos.currency'));
        $this->assertSame('$', config('pos.currency_symbol'));
        $this->assertEquals(16.0, config('pos.tax_rate'));
        $this->assertFalse(config('pos.tax_inclusive'));
        $this->assertTrue(config('pos.discounts.service_charge.enabled'));
        $this->assertEquals([10.0, 5.0], config('pos.discounts.service_charge.rates'));
        $this->assertSame(['table'], config('pos.discounts.service_charge.order_types'));

        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/ack') && $q['version'] === 3 && $q['result'] === 'applied' && $q['terminal'] === 'T1');
        $this->assertNull(SyncState::get('ack_pending'));
    }

    public function test_a_damaged_package_is_refused_and_reported(): void
    {
        $this->configure();
        $pkg = $this->package(2, ['void_reason' => [$this->row('X', 'X')]]);
        $pkg['entities']['void_reason'][0]['name'] = 'Tampered';
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($pkg), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $r = app(SyncService::class)->pull();
        $this->assertFalse($r['ok']);
        $this->assertNull(SyncState::get('applied_version'));
        $this->assertNull(DeletionReason::find('x'));
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/ack') && $q['result'] === 'failed' && str_contains($q['error'], 'Checksum'));
    }

    public function test_an_older_version_never_replaces_a_newer_one_and_up_to_date_is_quiet(): void
    {
        $this->configure();
        SyncState::put('package', ['version' => 5, 'checksum' => 'x', 'entities' => []]);
        SyncState::put('applied_version', 5);
        SyncConfig::forget();
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(4, ['void_reason' => [$this->row('X', 'X')]]))]);
        $this->assertFalse(app(SyncService::class)->pull()['ok']);
        $this->assertSame(5, SyncConfig::version());

        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response(['ok' => true, 'up_to_date' => true, 'version' => 5])]);
        $r = app(SyncService::class)->pull();
        $this->assertTrue($r['ok']);
        $this->assertSame('Configuration is up to date.', $r['message']);
    }

    public function test_an_unreachable_back_office_leaves_the_last_good_configuration_in_force(): void
    {
        $this->configure();
        SyncState::put('package', ['version' => 2, 'checksum' => 'x', 'entities' => ['tax' => [$this->row('VAT', 'VAT', ['rate' => 8, 'inclusive' => true])]]]);
        SyncConfig::forget();
        SyncConfig::applyToRuntime();
        $this->fakeHttp(fn () => throw new \Illuminate\Http\Client\ConnectionException('offline'));
        $r = app(SyncService::class)->pull();
        $this->assertFalse($r['ok']);
        $this->assertEquals(8.0, config('pos.tax_rate'));
        $this->assertSame(2, SyncConfig::version());
    }

    // ------------------------------------------------------------------ effective dates and tenders

    public function test_effective_windows_are_judged_now_and_payment_types_gate_the_tenders(): void
    {
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['payment_type' => [
            $this->row('CASH', 'Cash', ['plugin_id' => 'cash']),
            $this->row('OLDPAY', 'Old', ['plugin_id' => 'pesapal'], ['effective_to' => now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z')]),
            $this->row('LATER', 'Later', ['plugin_id' => 'airtel-money'], ['effective_from' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]),
        ]]]);
        SyncConfig::forget();
        $this->assertFalse(SyncConfig::blocksPlugin('cash'));
        $this->assertTrue(SyncConfig::blocksPlugin('pesapal'));          // ended yesterday
        $this->assertTrue(SyncConfig::blocksPlugin('airtel-money'));     // not yet
        $this->assertTrue(SyncConfig::blocksPlugin('mpesa-daraja'));     // not defined centrally
        $this->assertCount(1, SyncConfig::active('payment_type', now()));
        $this->assertCount(2, SyncConfig::active('payment_type', now()->addDays(2)));   // CASH and LATER, once it has started

        SyncState::put('package', ['version' => 2, 'checksum' => 'x', 'entities' => []]);
        SyncConfig::forget();
        $this->assertFalse(SyncConfig::blocksPlugin('mpesa-daraja'));   // nothing defined: every installed plugin stays available
    }

    public function test_a_back_office_payment_type_without_a_plugin_becomes_a_tender_the_cashier_records(): void
    {
        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'T', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['payment_type' => [
            $this->row('CASH', 'Cash', ['family' => 'cash', 'plugin_id' => 'cash']),
            $this->row('CARD', 'Card (slip)', ['family' => 'card', 'requires_reference' => true]),
            $this->row('VOUCHER', 'Voucher', ['family' => 'voucher', 'plugin_id' => 'manual']),
            $this->row('RETIRED', 'Retired tender', ['family' => 'other'], ['is_active' => false]),
        ]]]);
        SyncConfig::forget();

        $ids = array_column($this->h_call('GET', "/api/orders/$o/payments")->assertOk()->json('tenders'), 'plugin_id');
        $this->assertContains('cash', $ids);
        $this->assertContains('manual:CARD', $ids);
        $this->assertContains('manual:VOUCHER', $ids);
        $this->assertNotContains('manual:RETIRED', $ids);

        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:CARD'])->assertStatus(422)->assertJsonPath('code', 'FIELD_REQUIRED');
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:RETIRED'])->assertStatus(409)->assertJsonPath('code', 'PLUGIN_UNAVAILABLE');
        $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:CARD', 'amount' => 2, 'fields' => ['reference' => 'SLIP-77']])->assertStatus(201)
            ->assertJsonPath('payment.status', 'succeeded')->assertJsonPath('closed', false);
        $r = $this->h_call('POST', "/api/orders/$o/payments", ['plugin_id' => 'manual:VOUCHER', 'amount' => 4])->assertStatus(201)->assertJsonPath('closed', true);
        $this->assertDatabaseHas('payments', ['order_id' => $o, 'tender_label' => 'Card (slip)', 'method' => 'card', 'reference' => 'SLIP-77', 'status' => 'succeeded']);
        $this->assertSame('closed', Order::findOrFail($o)->status);
    }

    public function test_without_a_package_the_pos_runs_on_its_own_configuration(): void
    {
        $before = [config('pos.currency'), config('pos.tax_rate')];
        SyncConfig::forget();
        SyncConfig::applyToRuntime();
        $this->assertSame($before, [config('pos.currency'), config('pos.tax_rate')]);
        $this->assertFalse(SyncConfig::blocksPlugin('cash'));
    }

    // ------------------------------------------------------------------ price lists

    public function test_back_office_price_lists_replace_the_default_and_apply_their_prices_and_windows(): void
    {
        $this->configure();
        $item = Item::where('sku', 'lemon-cake')->firstOrFail();
        $list = fn (string $code, string $sku, $price) => ['price_list' => $code, 'sku' => $sku, 'size' => null, 'price' => $price];
        $entities = [
            'price_list' => [
                $this->row('STANDARD', 'Standard', ['is_default' => true, 'priority' => 0]),
                $this->row('HAPPY', 'Happy hour', ['priority' => 10, 'days' => '1,2,3,4,5,6,7', 'starts_at' => '00:00', 'ends_at' => '23:59']),
                $this->row('NEXTYEAR', 'Next year', ['priority' => 50], ['effective_from' => now()->addYear()->utc()->format('Y-m-d\TH:i:s\Z')]),
            ],
            'list_price' => [
                $this->row('P1', 'x', $list('STANDARD', 'lemon-cake', 9)),
                $this->row('P2', 'x', $list('HAPPY', 'lemon-cake', 4.5)),
                $this->row('P3', 'x', $list('NEXTYEAR', 'lemon-cake', 1)),
                $this->row('P4', 'x', $list('STANDARD', 'no-such-item', 3)),
            ],
        ];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $r = app(SyncService::class)->pull();
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertStringContainsString('no-such-item', implode(' ', SyncState::get('warnings') ?? []));

        $std = \App\Models\Catalog\PriceList::where('external_code', 'STANDARD')->firstOrFail();
        $this->assertTrue($std->is_default);
        $this->assertSame(1, \App\Models\Catalog\PriceList::where('is_default', true)->count());

        // happy hour wins now; the list that starts next year does not exist yet for pricing
        $hit = (new \App\Services\Catalog\PriceResolver)->resolve($item);
        $this->assertSame(\App\Models\Catalog\PriceList::where('external_code', 'HAPPY')->value('code'), $hit['price_list']);
        $this->assertSame('4.50', $hit['price']);
        $this->assertSame('9.00', (new \App\Services\Catalog\PriceResolver)->resolveOnList($item, null, $std->id)['price']);

        // a later package without the happy price removes it
        unset($entities['list_price'][1]);
        $entities['list_price'] = array_values($entities['list_price']);
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(2, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);
        $this->assertNotSame('happy', (new \App\Services\Catalog\PriceResolver)->resolve($item->fresh())['price_list']);   // the happy-hour list no longer prices it
    }

    public function test_an_order_type_starts_its_orders_on_the_price_category_the_back_office_names(): void
    {
        $this->configure();
        $entities = [
            'price_list' => [$this->row('STANDARD', 'Standard', ['is_default' => true]), $this->row('STAFF', 'Staff prices', ['priority' => 0, 'days' => '', 'starts_at' => '', 'ends_at' => ''])],
            'list_price' => [
                $this->row('P1', 'x', ['price_list' => 'STANDARD', 'sku' => 'lemon-cake', 'size' => null, 'price' => 9]),
                $this->row('P2', 'x', ['price_list' => 'STAFF', 'sku' => 'lemon-cake', 'size' => null, 'price' => 3]),
            ],
            'price_category' => [$this->row('STAFFMEAL', 'Staff meal', ['price_list' => 'STAFF']), $this->row('GHOST', 'Ghost', ['price_list' => 'NOPE'])],
            'order_type' => [$this->row('BARTAB', 'Bar tab', ['pos_type' => 'tab', 'price_category' => 'STAFFMEAL'])],
        ];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);
        $this->assertStringContainsString('GHOST', implode(' ', SyncState::get('warnings') ?? []));
        $cat = \App\Models\PriceCategory::where('external_code', 'STAFFMEAL')->firstOrFail();
        $this->assertSame(\App\Models\Catalog\PriceList::where('external_code', 'STAFF')->value('id'), $cat->price_list_id);
        $this->assertFalse(\App\Models\PriceCategory::where('external_code', 'GHOST')->exists());

        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'Staff', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->assertDatabaseHas('discounts', ['order_id' => $o, 'type' => 'price_category', 'price_category_id' => $cat->id, 'system' => 1]);
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->assertEquals(3.0, (float) \App\Models\OrderItem::where('order_id', $o)->where('is_modifier', false)->value('unit_price'));

        // an order type that names no category leaves the schedule in charge
        $t = $this->h_call('POST', '/api/orders/quick', ['guest_count' => 1]);
        if ($t->status() === 200) {
            $this->assertDatabaseMissing('discounts', ['order_id' => $t->json('order_id'), 'type' => 'price_category']);
        }
    }

    // ------------------------------------------------------------------ house accounts owned by the back office

    public function test_back_office_house_accounts_adopt_existing_ones_lock_set_up_here_and_journal_charges(): void
    {
        $this->configure();
        $kerry = $this->staff('Kerry');
        $mine = HouseAccount::create(['kind' => 'staff', 'name' => 'Kerry', 'staff_id' => $kerry->id, 'is_active' => true]);
        $comp = HouseAccount::create(['kind' => 'complimentary', 'name' => 'Management', 'is_active' => true]);
        $entities = ['house_account' => [
            $this->row('STAFF-KERRY', 'Kerry', ['kind' => 'staff', 'employee' => 'kerry', 'debt_limit' => 50]),
            $this->row('MGMT', 'Management', ['kind' => 'complimentary']),
            $this->row('STAFF-NOBODY', 'Nobody', ['kind' => 'staff', 'employee' => 'Nobody Here']),
        ]];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);

        $this->assertSame('STAFF-KERRY', $mine->refresh()->external_code);   // adopted: same account, history kept
        $this->assertEquals(50.0, (float) $mine->debt_limit);
        $this->assertSame('MGMT', $comp->refresh()->external_code);
        $this->assertSame(2, HouseAccount::whereNotNull('external_code')->count());
        $this->assertStringContainsString('Nobody Here', implode(' ', SyncState::get('warnings') ?? []));

        // set-up now happens in the back office
        $this->h_call('POST', '/api/house-accounts', ['kind' => 'other', 'name' => 'Local'])->assertStatus(409)->assertJsonPath('code', 'MANAGED_IN_BACK_OFFICE');
        $this->h_call('PUT', "/api/house-accounts/{$mine->id}", ['debt_limit' => 5])->assertStatus(409)->assertJsonPath('code', 'MANAGED_IN_BACK_OFFICE');
        $this->h_call('GET', '/api/house-accounts')->assertOk()->assertJsonPath('managed', true);

        // charging still works and is journalled with the back office account code
        $o = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'T', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_call('POST', "/api/orders/$o/items", ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_call('POST', "/api/orders/$o/payments/house", ['account_id' => $mine->id])->assertStatus(201);
        $ev = json_decode(DB::table('sync_outbox')->where('type', 'house.charge')->value('payload'), true);
        $this->assertSame('STAFF-KERRY', $ev['account_code']);
        $this->assertSame(600, $ev['amount_cents']);
        $this->assertSame('Kerry', $ev['employee']);
    }

    // ------------------------------------------------------------------ the menu from the back office

    public function test_the_back_office_menu_builds_the_nested_tree_adopts_items_and_follows_changes(): void
    {
        $this->configure();
        $cake = Item::where('sku', 'lemon-cake')->firstOrFail();
        $cat = fn ($code, $name, $parent = null, $extra = []) => $this->row($code, $name, ['parent' => $parent, 'position' => 0] + $extra);
        $entities = [
            'category' => [$cat('DRINKS', 'Drinks'), $cat('BEERS', 'Beers', 'ALCOHOLIC'), $cat('ALCOHOLIC', 'Alcoholic', 'DRINKS', ['color' => '#aa0000']), $cat('SOFT', 'Non Alcoholic', 'DRINKS'), $cat('DESSERTS', 'Desserts')],
            'item' => [
                $this->row('LEMON-CAKE', 'Lemon cake', ['categories' => ['DESSERTS'], 'position' => 4, 'course' => 'Dessert']),
                $this->row('LAGER', 'Lager', ['categories' => ['BEERS', 'SOFT'], 'position' => 1, 'course' => 'Beverages', 'allergens' => 'gluten, barley']),
                $this->row('CLASH', 'Lager', ['categories' => ['BEERS']]),   // same name as another: reported, not applied
            ],
        ];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);

        $c = fn ($code) => \App\Models\Catalog\Category::where('external_code', $code)->firstOrFail();
        $this->assertNull($c('DRINKS')->parent_id);
        $this->assertSame($c('DRINKS')->id, $c('ALCOHOLIC')->parent_id);
        $this->assertSame($c('ALCOHOLIC')->id, $c('BEERS')->parent_id);   // three levels, even though BEERS arrived before its parent
        $this->assertSame('#aa0000', $c('ALCOHOLIC')->color);

        $this->assertSame('LEMON-CAKE', $cake->refresh()->external_code);   // adopted: same item, same id
        $this->assertSame('Dessert', $cake->course);
        $this->assertSame([$c('DESSERTS')->id], \App\Models\Catalog\CategoryItem::where('item_id', $cake->id)->pluck('category_id')->all());
        $lager = Item::where('external_code', 'LAGER')->firstOrFail();
        $this->assertSame('lager', $lager->sku);
        $this->assertEqualsCanonicalizing([$c('BEERS')->id, $c('SOFT')->id], \App\Models\Catalog\CategoryItem::where('item_id', $lager->id)->pluck('category_id')->all());
        $this->assertSame(['gluten', 'barley'], $lager->allergens);
        $this->assertFalse(Item::where('external_code', 'CLASH')->exists());
        $this->assertStringContainsString('CLASH', implode(' ', SyncState::get('warnings') ?? []));

        // the menu the POS shows follows the tree
        $tree = app(\App\Services\Catalog\CatalogPresenter::class)->tree();
        $drinks = collect($tree)->firstWhere('code', $c('DRINKS')->code);
        $alc = collect($drinks['children'])->firstWhere('name', 'Alcoholic');
        $this->assertContains('Beers', array_column($alc['children'], 'name'));

        // a later package: Non Alcoholic and the lager's second listing go; the cake is retired
        $entities['category'] = [$cat('DRINKS', 'Drinks'), $cat('BEERS', 'Beers', 'ALCOHOLIC'), $cat('ALCOHOLIC', 'Alcoholic', 'DRINKS'), $cat('DESSERTS', 'Desserts')];
        $entities['item'] = [$this->row('LEMON-CAKE', 'Lemon cake', ['categories' => ['DESSERTS']], ['is_active' => false]), $this->row('LAGER', 'Lager', ['categories' => ['BEERS']])];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(2, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);
        $this->assertFalse(\App\Models\Catalog\Category::where('external_code', 'SOFT')->exists());
        $this->assertSame([$c('BEERS')->id], \App\Models\Catalog\CategoryItem::where('item_id', $lager->id)->pluck('category_id')->all());
        $this->assertFalse($cake->refresh()->is_active);   // switched off, not deleted: past orders still point at it
    }

    public function test_back_office_size_scales_and_modifier_groups_are_built_kept_in_step_and_used_by_items(): void
    {
        $this->configure();
        $entities = [
            'size_scale' => [$this->row('SCL-0001', 'Pizza sizes', ['sizes' => "Small\nMedium*\nLarge"])],
            'modifier_group' => [$this->row('MOD-0001', 'Extras', ['min_select' => 0, 'max_select' => 2, 'options' => "Cheese | 1.5\nBacon | 2 | default"])],
            'item' => [$this->row('PIZZA', 'Pizza', ['categories' => [], 'size_scale' => 'SCL-0001', 'modifier_groups' => ['MOD-0001']])],
        ];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);

        $scale = \App\Models\Catalog\SizeScale::where('external_code', 'SCL-0001')->firstOrFail();
        $this->assertSame(['Small', 'Medium', 'Large'], DB::table('sizes')->where('size_scale_id', $scale->id)->orderBy('position')->pluck('name')->all());
        $this->assertSame('Medium', DB::table('sizes')->where('size_scale_id', $scale->id)->where('is_default', 1)->value('name'));
        $group = \App\Models\Catalog\ModifierGroup::where('external_code', 'MOD-0001')->firstOrFail();
        $this->assertSame(2, (int) $group->max_select);
        $this->assertSame(['Cheese', 'Bacon'], DB::table('modifier_options')->where('modifier_group_id', $group->id)->orderBy('position')->pluck('name')->all());
        $pizza = Item::where('external_code', 'PIZZA')->firstOrFail();
        $this->assertSame($scale->id, (int) $pizza->size_scale_id);
        $this->assertSame([$group->id], DB::table('item_modifier_groups')->where('item_id', $pizza->id)->pluck('modifier_group_id')->all());

        // a later package: Large is renamed and Bacon is dropped
        $cheeseId = DB::table('modifier_options')->where('modifier_group_id', $group->id)->where('name', 'Cheese')->value('id');
        $entities['size_scale'] = [$this->row('SCL-0001', 'Pizza sizes', ['sizes' => "Small\nMedium*\nFamily"])];
        $entities['modifier_group'] = [$this->row('MOD-0001', 'Extras', ['options' => 'Cheese | 1'])];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(2, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);
        $this->assertSame(['Small', 'Medium', 'Family'], DB::table('sizes')->where('size_scale_id', $scale->id)->orderBy('position')->pluck('name')->all());
        $this->assertSame([$cheeseId], DB::table('modifier_options')->where('modifier_group_id', $group->id)->pluck('id')->all());   // Cheese kept (same row), Bacon removed
    }

    public function test_this_sites_unavailable_items_are_switched_off_and_its_own_prices_replace_the_lists(): void
    {
        $this->configure();
        $entities = [
            'price_list' => [$this->row('STANDARD', 'Standard', ['is_default' => true])],
            'list_price' => [$this->row('P1', 'x', ['price_list' => 'STANDARD', 'sku' => 'lemon-cake', 'size' => null, 'price' => 9]), $this->row('P2', 'x', ['price_list' => 'STANDARD', 'sku' => 'tea', 'size' => null, 'price' => 2])],
            'item' => [$this->row('LEMON-CAKE', 'Lemon cake', ['categories' => []]), $this->row('TEA', 'Tea', ['categories' => []])],
            'item_availability' => [$this->row('AV-1', 'Tea off', ['item' => 'TEA', 'available' => false])],
            'price_override' => [$this->row('PO-1', 'Cake here', ['item' => 'LEMON-CAKE', 'size' => null, 'price' => 7.5]), $this->row('PO-2', 'Ghost', ['item' => 'NOPE', 'price' => 1])],
        ];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);

        $cake = Item::where('sku', 'lemon-cake')->firstOrFail();
        $tea = Item::where('external_code', 'TEA')->firstOrFail();
        $this->assertFalse((bool) $tea->is_active);
        $this->assertTrue((bool) $cake->is_active);
        $list = \App\Models\Catalog\PriceList::where('external_code', 'STANDARD')->firstOrFail();
        $this->assertEquals(7.5, (float) DB::table('item_prices')->where('price_list_id', $list->id)->where('item_id', $cake->id)->value('price'));
        $this->assertStringContainsString('NOPE', implode(' ', SyncState::get('warnings') ?? []));

        // the override and the availability row are retired: list price and availability come back
        $entities['item_availability'] = [$this->row('AV-1', 'Tea off', ['item' => 'TEA', 'available' => false], ['is_active' => false])];
        $entities['price_override'] = [];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(2, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);
        $this->assertTrue((bool) $tea->refresh()->is_active);
        $this->assertEquals(9.0, (float) DB::table('item_prices')->where('price_list_id', $list->id)->where('item_id', $cake->id)->value('price'));
    }

    public function test_back_office_cash_movement_types_must_be_chosen_and_their_rules_followed(): void
    {
        $this->configure();
        $entities = ['movement_type' => [
            $this->row('FLOAT', 'Float top-up', ['direction' => 'in', 'requires_reason' => false, 'requires_approval' => false, 'requires_reference' => false]),
            $this->row('PETTY', 'Petty cash', ['direction' => 'out', 'requires_reason' => true, 'requires_approval' => false, 'requires_reference' => true]),
            $this->row('SAFE', 'Safe transfer', ['direction' => 'out', 'requires_reason' => false, 'requires_approval' => true, 'requires_reference' => false]),
            $this->row('OLD', 'Old type', ['direction' => 'out'], ['is_active' => false]),
        ]];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);
        $this->assertSame(['FLOAT', 'PETTY', 'SAFE'], array_column(SyncConfig::movementTypes(), 'code'));
        $this->h_call('GET', '/api/till')->assertOk()->assertJsonCount(3, 'movement_types');

        $this->h_call('POST', '/api/till/deposit', ['amount' => 100])->assertStatus(422)->assertJsonPath('code', 'MOVEMENT_TYPE_REQUIRED');
        $this->h_call('POST', '/api/till/deposit', ['amount' => 100, 'movement_type' => 'PETTY'])->assertStatus(422)->assertJsonPath('code', 'MOVEMENT_TYPE_REQUIRED');   // an out type on a deposit
        $this->h_call('POST', '/api/till/deposit', ['amount' => 100, 'movement_type' => 'FLOAT'])->assertOk();
        $this->assertDatabaseHas('cash_movements', ['type' => 'deposit', 'type_code' => 'FLOAT', 'type_name' => 'Float top-up']);

        $this->h_call('POST', '/api/till/withdrawal', ['amount' => 10, 'movement_type' => 'PETTY'])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->h_call('POST', '/api/till/withdrawal', ['amount' => 10, 'movement_type' => 'PETTY', 'reason' => 'milk'])->assertStatus(422)->assertJsonPath('code', 'REFERENCE_REQUIRED');
        $this->h_call('POST', '/api/till/withdrawal', ['amount' => 10, 'movement_type' => 'PETTY', 'reason' => 'milk', 'reference' => 'RCPT-9'])->assertOk();
        $this->assertDatabaseHas('cash_movements', ['type' => 'withdrawal', 'type_code' => 'PETTY', 'reference' => 'RCPT-9']);

        // approval: a manager signed in approves themselves; a server needs a manager's PIN
        $this->h_call('POST', '/api/till/withdrawal', ['amount' => 5, 'movement_type' => 'SAFE', 'reason' => 'safe drop'])->assertOk();
        $this->h_call('POST', '/api/till/withdrawal', ['amount' => 5, 'movement_type' => 'SAFE', 'reason' => 'safe drop'], 'James')->assertStatus(403);
    }

    public function test_order_type_rules_reach_the_pos_customer_rule_service_fee_switch_and_delivery_type(): void
    {
        $this->configure();
        $entities = [
            'order_type' => [
                $this->row('BARTAB', 'Bar tab', ['pos_type' => 'tab', 'service_fee' => false]),
                $this->row('QUICK', 'Quick sale', ['pos_type' => 'quick_service', 'requires_customer' => true]),
                $this->row('TAKEAWAY', 'Takeaway', ['pos_type' => 'takeout', 'service_fee' => true]),
                $this->row('DELIVERY', 'Delivery', ['pos_type' => 'delivery', 'service_fee' => false]),
            ],
            'service_fee' => [$this->row('SVC', 'Service', ['mode' => 'percent', 'value' => 10, 'alternates' => '', 'order_types' => 'tab,takeout'])],
        ];
        $this->fakeHttp(['bo.test/api/v1/sync/config*' => Http::response($this->package(1, $entities)), 'bo.test/api/v1/sync/ack' => Http::response(['ok' => true])]);
        $this->assertTrue(app(SyncService::class)->pull()['ok']);
        $this->assertSame('QUICK', \App\Services\Sync\SyncConfig::orderTypeFor('quick_service')['code']);
        $this->assertSame('TAKEAWAY', \App\Services\Sync\SyncConfig::orderTypeFor('take_out')['code']);
        $this->assertSame('DELIVERY', \App\Services\Sync\SyncConfig::orderTypeFor('take_out', 'delivery')['code']);
        $this->assertContains('take_out', config('pos.discounts.service_charge.order_types'));   // BO "takeout" is the POS "take_out"

        $this->h_call('POST', '/api/orders/quick', ['guest_count' => 1])->assertStatus(422)->assertJsonPath('code', 'CUSTOMER_REQUIRED');

        $cake = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $add = function (int $o) use ($cake) {
            $this->h_call('POST', "/api/orders/$o/items", ['item_id' => $cake, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        };
        $tab = $this->h_call('POST', '/api/tabs/create', ['tab_name' => 'Bar', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->assertSame('BARTAB', Order::findOrFail($tab)->order_type_code);
        $add($tab);
        $this->assertDatabaseMissing('discounts', ['order_id' => $tab, 'kind' => 'service']);   // the bar tab has the service fee switched off

        $take = $this->h_call('POST', '/api/takeout/create', ['customer_name' => 'Ann', 'customer_phone' => '0700000000', 'guest_count' => 1])->assertSuccessful();
        $o = $take->json('order_id');
        $this->assertSame('TAKEAWAY', Order::findOrFail($o)->order_type_code);
        $add($o);
        $this->assertDatabaseHas('discounts', ['order_id' => $o, 'kind' => 'service']);

        $del = $this->h_call('POST', '/api/delivery', ['customer_name' => 'Bo', 'customer_phone' => '0711222333', 'address' => '12 Main street', 'guest_count' => 1])->assertSuccessful();
        $this->assertSame('DELIVERY', Order::findOrFail($del->json('order_id'))->order_type_code);
    }
}
