<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Models\Reservation;
use Illuminate\Support\Carbon;

/** The sign-in screen's notification feed and the manager's announcements. */
class NoticesTest extends PosApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::today()->setTime(12, 0));
        config(['pos.license.expires' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function booking(string $at, array $over = []): Reservation
    {
        return Reservation::create($over + [
            'kind' => 'reservation', 'status' => 'booked', 'starts_at' => Carbon::today()->setTimeFromTimeString($at), 'duration_minutes' => 120,
            'table_ids' => [], 'guests' => 2, 'customer_name' => 'Secret Person', 'phone' => '0700123456', 'created_by_staff_id' => $this->staff('Kerry')->id,
        ]);
    }

    public function test_the_feed_is_public_empty_by_default_and_has_no_hard_coded_cards(): void
    {
        $this->getJson('/api/notices/login')->assertOk()->assertJsonPath('notices', [])->assertJsonPath('license', null);
        $html = file_get_contents(resource_path('pages/index.html'));
        $this->assertStringNotContainsString('Dining Room', $html);
        $this->assertStringNotContainsString('License expires: 1/12', $html);
        $this->assertStringContainsString('id="noticeStack"', $html);
    }

    public function test_bookings_show_time_party_and_rooms_but_never_a_name_or_phone_and_late_ones_come_first(): void
    {
        $room = \App\Models\RestaurantTable::firstOrFail();
        $this->booking('16:00', ['kind' => 'banquet', 'guests' => 6, 'table_ids' => [$room->id]]);
        $late = $this->booking('11:00');
        $this->booking('13:00', ['status' => 'canceled']);
        $this->booking('14:00', ['status' => 'seated']);

        $res = $this->getJson('/api/notices/login')->assertOk();
        $n = collect($res->json('notices'));
        $this->assertCount(2, $n);
        $this->assertSame('r'.$late->id, $n[0]['id']);
        $this->assertSame('critical', $n[0]['level']);
        $this->assertSame(60, $n[0]['late_minutes']);
        $this->assertSame('Banquet (6)', $n[1]['title']);
        $this->assertSame($room->label, $n[1]['body']);
        $this->assertStringNotContainsString('Secret Person', $res->getContent());
        $this->assertStringNotContainsString('0700123456', $res->getContent());
    }

    public function test_announcements_respect_their_window_and_the_sign_in_switch(): void
    {
        $s = $this->staff('Kerry')->id;
        Notice::create(['title' => 'Showing', 'level' => 'warning', 'created_by_staff_id' => $s]);
        Notice::create(['title' => 'Ended', 'ends_at' => now()->subHour(), 'created_by_staff_id' => $s]);
        Notice::create(['title' => 'Later', 'starts_at' => now()->addHour(), 'created_by_staff_id' => $s]);
        Notice::create(['title' => 'Staff only', 'show_on_login' => false, 'created_by_staff_id' => $s]);

        $titles = collect($this->getJson('/api/notices/login')->json('notices'))->pluck('title')->all();
        $this->assertSame(['Showing'], $titles);
    }

    public function test_licence_warns_before_expiry_and_when_expired_and_is_hidden_when_not_configured(): void
    {
        config(['pos.license.expires' => now()->addDays(10)->toDateString()]);
        $r = $this->getJson('/api/notices/login')->assertOk();
        $this->assertSame('soon', $r->json('license.state'));
        $this->assertSame('Licence expires soon', $r->json('notices.0.title'));

        config(['pos.license.expires' => now()->subDay()->toDateString()]);
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'expired')->assertJsonPath('notices.0.level', 'critical');

        config(['pos.license.expires' => now()->addDays(200)->toDateString()]);
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'ok')->assertJsonPath('notices', []);
    }

    public function test_the_licence_from_the_back_office_counts_down_offline_and_never_blocks(): void
    {
        $put = fn (string $state, string $exp, int $grace = 7) => \App\Services\Sync\SyncState::put('license', ['state' => $state, 'plan' => 'standard', 'expires_at' => $exp, 'grace_days' => $grace, 'message' => null]);

        $put('valid', now()->addDays(60)->toIso8601String());
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'ok')->assertJsonPath('notices', []);

        // Valid, but this till has not heard from the Back Office for 40 days: it says so
        \App\Services\Sync\SyncState::put('license', ['state' => 'valid', 'expires_at' => now()->addDays(60)->toIso8601String(), 'grace_days' => 7, 'received_at' => now()->subDays(40)->toIso8601String()]);
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'soon')->assertJsonPath('license.confirmed_days_ago', 40);

        $put('valid', now()->addDays(5)->toIso8601String());
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'soon')->assertJsonPath('notices.0.level', 'warning');

        // The till has been offline since: the stored date alone moves it into grace, then expired.
        $put('valid', now()->subDays(2)->toIso8601String());
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'grace')->assertJsonPath('notices.0.level', 'warning');
        $put('valid', now()->subDays(20)->toIso8601String());
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'expired')->assertJsonPath('notices.0.level', 'critical');

        $put('revoked', now()->addDays(20)->toIso8601String());
        $this->getJson('/api/notices/login')->assertJsonPath('license.state', 'expired');

        \App\Services\Sync\SyncState::put('license', ['state' => 'not_required']);
        $this->getJson('/api/notices/login')->assertJsonPath('license', null);
    }

    public function test_a_manager_posts_and_removes_announcements_and_a_waiter_cannot(): void
    {
        $post = fn ($as, $b) => $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('n', true)])->postJson('/api/notices', $b);

        $post('James', ['title' => 'x'])->assertStatus(403);
        $this->signIn('James')->getJson('/api/notices')->assertStatus(403);

        $id = $post('Kerry', ['title' => 'Closed Monday', 'body' => 'Public holiday', 'level' => 'warning'])->assertStatus(201)->assertJsonPath('notice.state', 'showing')->json('notice.id');
        $this->assertSame('Closed Monday', $this->getJson('/api/notices/login')->json('notices.0.title'));
        $this->assertDatabaseHas('audit_log', ['event_type' => 'notice_saved']);

        $post('Kerry', ['title' => 'Bad', 'ends_at' => now()->subDay()->toDateTimeString()])->assertStatus(422);
        $post('Kerry', ['title' => '', 'level' => 'info'])->assertStatus(422);

        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('d', true)])->deleteJson("/api/notices/$id")->assertOk();
        $this->getJson('/api/notices/login')->assertJsonPath('notices', []);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'notice_removed']);
    }

    public function test_the_menu_button_is_only_for_those_who_manage_notices(): void
    {
        $this->assertSame('enabled', $this->signIn('Kerry')->getJson('/api/dashboard/actions')->json('actions')['service.notices']['state']);
        $this->assertSame('hidden', $this->signIn('James')->getJson('/api/dashboard/actions')->json('actions')['service.notices']['state']);
    }

    public function test_a_newer_pos_version_told_by_the_back_office_shows_on_the_sign_in_screen(): void
    {
        $this->assertSame([], collect($this->getJson('/api/notices/login')->json('notices'))->where('source', 'version')->all());

        \App\Services\Sync\SyncState::put('version_info', ['state' => 'update_available', 'latest' => '2026.12.9', 'current' => '2026.12.2', 'notes' => 'Guests are asked when a table opens.', 'required_by' => null]);
        $n = collect($this->getJson('/api/notices/login')->json('notices'))->firstWhere('source', 'version');
        $this->assertSame('info', $n['level']);
        $this->assertStringContainsString('2026.12.9', $n['body']);

        \App\Services\Sync\SyncState::put('version_info', ['state' => 'update_due', 'latest' => '2026.12.9', 'current' => '2026.12.2', 'required_by' => '2027-01-31']);
        $n = collect($this->getJson('/api/notices/login')->json('notices'))->firstWhere('source', 'version');
        $this->assertSame('warning', $n['level']);
        $this->assertStringContainsString('2027-01-31', $n['body']);

        \App\Services\Sync\SyncState::put('version_info', ['state' => 'current', 'latest' => '2026.12.2', 'current' => '2026.12.2']);
        $this->assertNull(collect($this->getJson('/api/notices/login')->json('notices'))->firstWhere('source', 'version'));
    }

}
