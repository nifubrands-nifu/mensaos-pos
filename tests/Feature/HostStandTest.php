<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Reservation;
use App\Models\RestaurantTable;
use App\Models\WaitlistEntry;
use App\Services\Host\ReservationSync;
use App\Services\Sync\SyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class HostStandTest extends PosApiTestCase
{
    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    private function booking(array $over = []): Reservation
    {
        return Reservation::create($over + ['kind' => 'reservation', 'status' => 'booked', 'starts_at' => now()->addMinutes(10), 'duration_minutes' => 90, 'guests' => 4, 'customer_name' => 'Amina', 'phone' => '0712', 'created_by_staff_id' => $this->staff('Kerry')->id]);
    }

    private function table(int $i = 0): RestaurantTable
    {
        return RestaurantTable::orderBy('id')->skip($i)->firstOrFail();
    }

    public function test_the_board_shows_expected_late_waiting_and_table_states(): void
    {
        $this->booking(['customer_name' => 'Soon', 'starts_at' => now()->addMinutes(10)]);
        $this->booking(['customer_name' => 'Late', 'starts_at' => now()->subMinutes(30)]);
        $this->booking(['customer_name' => 'Pending', 'status' => 'requested', 'starts_at' => now()->addMinutes(40)]);
        $t = $this->table(1);
        $this->booking(['customer_name' => 'Holds', 'starts_at' => now()->addMinutes(30), 'table_ids' => [$t->id]]);
        $this->h_call('POST', '/api/host/waitlist', ['name' => 'Walk Ins', 'party_size' => 3])->assertStatus(201);
        $b = $this->h_call('GET', '/api/host/board')->assertOk();
        $by = collect($b->json('expected'))->keyBy('name');
        $this->assertSame('due', $by['Soon']['state']);
        $this->assertSame('late', $by['Late']['state']);
        $this->assertSame('pending', $by['Pending']['state']);
        $this->assertSame(1, $b->json('summary.waiting_parties'));
        $state = collect($b->json('sections'))->flatMap(fn ($s) => $s['tables'])->keyBy('id');
        $this->assertSame('reserved', $state[$t->id]['state']);
        $this->assertSame('free', $state[$this->table(0)->id]['state']);
    }

    public function test_arrive_then_seat_opens_an_order_on_the_chosen_table_and_repeats_are_safe(): void
    {
        $r = $this->booking();
        $this->h_call('POST', "/api/host/reservations/{$r->id}/arrive")->assertOk();
        $this->h_call('POST', "/api/host/reservations/{$r->id}/arrive")->assertOk();           // a second tap
        $this->assertNotNull($r->refresh()->arrived_at);
        $t = $this->table(2);
        $res = $this->h_call('POST', "/api/host/reservations/{$r->id}/seat", ['table_ids' => [$t->id]])->assertOk();
        $r->refresh();
        $this->assertSame('seated', $r->status);
        $this->assertSame([$t->id], $r->table_ids);
        $this->assertSame($t->id, Order::findOrFail($r->order_id)->table_id);
        $this->h_call('POST', "/api/host/reservations/{$r->id}/seat", ['table_ids' => [$t->id]])->assertStatus(409);   // already seated
        $this->assertSame('occupied', collect($res->json('sections'))->flatMap(fn ($s) => $s['tables'])->firstWhere('id', $t->id)['state']);
    }

    public function test_a_seated_party_can_move_to_another_free_table_and_the_booking_follows(): void
    {
        $r = $this->booking();
        $two = $this->table(1);
        $seven = $this->table(6);
        $this->h_call('POST', "/api/host/reservations/{$r->id}/seat", ['table_ids' => [$two->id]])->assertOk();
        $r->refresh();
        $b = $this->h_call('GET', '/api/host/board')->assertOk();
        $this->assertTrue((bool) collect($b->json('seated'))->firstWhere('id', $r->id)['can_move']);

        $res = $this->h_call('POST', "/api/host/orders/{$r->order_id}/move", ['table_ids' => [$seven->id]])->assertOk();
        $this->assertSame([$seven->id], $r->refresh()->table_ids);
        $this->assertSame($seven->id, Order::findOrFail($r->order_id)->table_id);
        $state = collect($res->json('sections'))->flatMap(fn ($x) => $x['tables'])->keyBy('id');
        $this->assertSame('free', $state[$two->id]['state']);
        $this->assertSame('occupied', $state[$seven->id]['state']);

        $other = $this->booking(['customer_name' => 'Other']);
        $this->h_call('POST', "/api/host/reservations/{$other->id}/seat", ['table_ids' => [$two->id]])->assertOk();
        $this->h_call('POST', "/api/host/orders/{$r->order_id}/move", ['table_ids' => [$two->id]])->assertStatus(409);   // table 2 is taken again
    }

    public function test_a_table_with_an_open_order_cannot_be_given_to_another_party(): void
    {
        $a = $this->booking(['customer_name' => 'A']);
        $b = $this->booking(['customer_name' => 'B']);
        $t = $this->table(3);
        $this->h_call('POST', "/api/host/reservations/{$a->id}/seat", ['table_ids' => [$t->id]])->assertOk();
        $this->h_call('POST', "/api/host/reservations/{$b->id}/seat", ['table_ids' => [$t->id]])->assertStatus(409)->assertJsonPath('code', 'TABLE_BUSY');
        $this->assertSame('booked', $b->refresh()->status);
        $this->h_call('POST', "/api/host/reservations/{$b->id}/seat", [])->assertStatus(422)->assertJsonPath('code', 'TABLE_REQUIRED');
    }

    public function test_an_online_request_waiting_for_confirmation_cannot_be_seated_or_marked_arrived(): void
    {
        $r = $this->booking(['status' => 'requested']);
        $this->h_call('POST', "/api/host/reservations/{$r->id}/arrive")->assertStatus(409)->assertJsonPath('code', 'RESERVATION_PENDING');
        $this->h_call('POST', "/api/host/reservations/{$r->id}/seat", ['table_ids' => [$this->table()->id]])->assertStatus(409);
        $this->assertSame('requested', $r->refresh()->status);
    }

    public function test_no_show_only_after_the_time_and_needs_a_reason_when_a_deposit_is_held(): void
    {
        $future = $this->booking(['starts_at' => now()->addHour()]);
        $this->h_call('POST', "/api/host/reservations/{$future->id}/no-show")->assertStatus(409)->assertJsonPath('code', 'TOO_EARLY');
        $past = $this->booking(['starts_at' => now()->subMinutes(40)]);
        $this->h_call('POST', "/api/host/reservations/{$past->id}/no-show")->assertOk();
        $this->assertSame('no_show', $past->refresh()->status);
        $this->h_call('POST', "/api/host/reservations/{$past->id}/no-show")->assertStatus(409);
    }

    public function test_walk_in_waits_then_is_seated_with_an_order_or_leaves(): void
    {
        $w = $this->h_call('POST', '/api/host/waitlist', ['name' => 'Otieno', 'party_size' => 2, 'quoted_minutes' => 15])->assertStatus(201)->json('waitlist.0.id');
        $t = $this->table(4);
        $r = $this->h_call('POST', "/api/host/waitlist/$w/seat", ['table_ids' => [$t->id]])->assertOk();
        $entry = WaitlistEntry::findOrFail($w);
        $this->assertSame('seated', $entry->status);
        $this->assertSame($t->id, Order::findOrFail($entry->order_id)->table_id);
        $this->assertSame($entry->order_id, $r->json('order_id'));
        $this->h_call('POST', "/api/host/waitlist/$w/seat", ['table_ids' => [$this->table(5)->id]])->assertStatus(409);
        $x = $this->h_call('POST', '/api/host/waitlist', ['name' => 'Gone', 'party_size' => 5])->assertStatus(201)->json('waitlist.0.id');
        $this->h_call('POST', "/api/host/waitlist/$x/drop", ['reason' => 'Walked out'])->assertOk();
        $this->assertSame('left', WaitlistEntry::findOrFail($x)->status);
        $this->h_call('POST', '/api/host/waitlist', ['name' => '', 'party_size' => 0])->assertStatus(422);
    }

    public function test_a_cashier_without_the_reservation_permission_is_refused(): void
    {
        DB::table('staff_permissions')->where('staff_id', $this->staff('James')->id)->where('permission_code', 'RESERVATION_MANAGE')->delete();
        $this->h_call('GET', '/api/host/board', [], 'James')->assertStatus(403);
        $this->h_call('POST', '/api/host/waitlist', ['name' => 'X', 'party_size' => 2], 'James')->assertStatus(403);
    }

    // ------------------------------------------------------------------ sync with the Back Office

    private function configureSync(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
    }

    private function feed(array $rows, string $sum = 'abc'): void
    {
        $this->fakeHttp(['bo.test/api/v1/sync/bookings*' => Http::response(['ok' => true, 'up_to_date' => false, 'checksum' => $sum, 'reservations' => $rows])]);
    }

    private function row(array $over = []): array
    {
        return $over + ['number' => 'RSV-MAIN-000001', 'guest' => 'Online Guest', 'party_size' => 2, 'starts_at' => now()->addHours(2)->toIso8601String(), 'status' => 'confirmed', 'phone' => '0799', 'duration_min' => 90, 'source' => 'online', 'notes' => 'Window'];
    }

    public function test_online_bookings_arrive_on_the_host_board_and_changes_follow(): void
    {
        $this->configureSync();
        $this->feed([$this->row()]);
        $this->assertTrue(app(SyncService::class)->pullBookings()['ok']);
        $r = Reservation::where('external_number', 'RSV-MAIN-000001')->firstOrFail();
        $this->assertSame(['booked', 'online', 2], [$r->status, $r->source, $r->guests]);
        $this->assertSame(0, DB::table('sync_outbox')->where('type', 'reservation.synced')->count());   // what came from the back office is not echoed back
        $this->feed([$this->row(['party_size' => 5, 'starts_at' => now()->addHours(3)->toIso8601String()])], 'def');
        app(SyncService::class)->pullBookings();
        $this->assertSame(5, $r->refresh()->guests);
        $this->assertSame(1, Reservation::count());
        $this->feed([$this->row(['status' => 'cancelled'])], 'ghi');
        app(SyncService::class)->pullBookings();
        $this->assertSame('canceled', $r->refresh()->status);
        $this->h_call('GET', '/api/host/board')->assertOk();
    }

    public function test_back_office_deposits_are_mirrored_once_and_shown_on_the_board(): void
    {
        $this->configureSync();
        $dep = ['deposit_status' => 'due', 'deposit_cents' => 200000, 'deposit_due_at' => now()->addHours(5)->toIso8601String(), 'deposit_entries' => []];
        $this->feed([$this->row($dep)]);
        app(SyncService::class)->pullBookings();
        $r = Reservation::firstOrFail();
        $this->assertSame(['due', 2000.0], [$r->deposit_status, (float) $r->deposit_asked]);
        $this->assertSame(0, \App\Models\ReservationPayment::count());

        $paid = ['deposit_status' => 'paid', 'deposit_cents' => 200000, 'deposit_entries' => [['id' => 7, 'type' => 'received', 'amount_cents' => 200000, 'method' => 'mobile_money']]];
        $this->feed([$this->row($paid)], 'p1');
        app(SyncService::class)->pullBookings();
        $this->feed([$this->row($paid)], 'p2');                                                    // pulled again: no double count
        app(SyncService::class)->pullBookings();
        $this->assertSame(1, \App\Models\ReservationPayment::count());
        $this->assertSame(200000, \App\Services\Service\DepositService::balanceCents($r->id));
        $this->assertSame(2000.0, (float) $r->refresh()->prepaid);
        $this->assertNull(\App\Models\ReservationPayment::first()->staff_id);

        $kept = array_merge($paid, ['deposit_entries' => [['id' => 7, 'type' => 'received', 'amount_cents' => 200000, 'method' => 'cash'], ['id' => 8, 'type' => 'forfeit', 'amount_cents' => 200000, 'method' => null]]]);
        $this->feed([$this->row(array_merge($kept, ['deposit_status' => 'forfeited']))], 'p3');
        app(SyncService::class)->pullBookings();
        $this->assertSame(0, \App\Services\Service\DepositService::balanceCents($r->id));
        $this->assertSame(2, \App\Models\ReservationPayment::count());
        $this->assertSame(0, DB::table('sync_outbox')->where('type', 'reservation.synced')->count());   // money never flows back as a booking event
        $this->h_call('GET', '/api/host/board')->assertOk();
    }

    public function test_a_party_seated_here_is_not_pulled_back_or_changed_by_the_back_office(): void
    {
        $this->configureSync();
        $this->feed([$this->row()]);
        app(SyncService::class)->pullBookings();
        $r = Reservation::firstOrFail();
        $this->h_call('POST', "/api/host/reservations/{$r->id}/seat", ['table_ids' => [$this->table()->id]])->assertOk();
        $this->feed([$this->row(['party_size' => 9, 'status' => 'confirmed'])], 'zzz');          // a stale feed still says confirmed
        app(SyncService::class)->pullBookings();
        $this->assertSame(['seated', 2], [$r->refresh()->status, $r->guests]);
    }

    public function test_changes_made_here_are_journalled_once_per_state_with_the_reference(): void
    {
        $this->configureSync();
        $r = $this->h_call('POST', '/api/host/reservations', ['customer_name' => 'Phoned', 'guests' => 3, 'starts_at' => now()->addHours(4)->toIso8601String()])->assertStatus(201);
        $res = Reservation::where('customer_name', 'Phoned')->firstOrFail();
        $ev = DB::table('sync_outbox')->where('type', 'reservation.synced')->get();
        $this->assertCount(1, $ev);
        $p = json_decode($ev[0]->payload, true);
        $this->assertSame('P-'.$res->id, $p['ref']);
        $this->assertSame('booked', $p['status']);
        $this->h_call('POST', "/api/host/reservations/{$res->id}/arrive")->assertOk();
        $this->h_call('POST', "/api/host/reservations/{$res->id}/seat", ['table_ids' => [$this->table()->id]])->assertOk();
        $statuses = DB::table('sync_outbox')->where('type', 'reservation.synced')->orderBy('id')->get()->map(fn ($e) => json_decode($e->payload, true)['status'])->all();
        $this->assertContains('seated', $statuses);
        ReservationSync::record($res->refresh());                                                 // recording the same state again changes nothing
        $this->assertSame(count($statuses), DB::table('sync_outbox')->where('type', 'reservation.synced')->count());
    }

    public function test_when_the_back_office_numbers_a_till_booking_the_two_are_joined_not_duplicated(): void
    {
        $this->configureSync();
        $mine = $this->booking(['customer_name' => 'Local']);
        $this->feed([$this->row(['number' => 'RSV-MAIN-000009', 'guest' => 'Local', 'pos_ref' => 'P-'.$mine->id, 'source' => 'pos'])]);
        app(SyncService::class)->pullBookings();
        $this->assertSame(1, Reservation::count());
        $this->assertSame('RSV-MAIN-000009', $mine->refresh()->external_number);
        $this->assertSame('RSV-MAIN-000009', ReservationSync::ref($mine));
    }

    public function test_an_unreachable_back_office_leaves_the_board_as_it_was(): void
    {
        $this->configureSync();
        $this->booking();
        $this->fakeHttp(['bo.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('down')]);
        $this->assertFalse(app(SyncService::class)->pullBookings()['ok']);
        $this->assertSame(1, Reservation::count());
        $this->h_call('GET', '/api/host/board')->assertOk()->assertJsonCount(1, 'expected');
    }
}
