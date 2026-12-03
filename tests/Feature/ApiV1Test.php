<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\Staff;
use App\Services\Push\Notifier;
use App\Services\Push\WebPush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** API v1: PIN sign-in to a bearer token, the same endpoints without cookies, notifications and Web Push. */
class ApiV1Test extends PosApiTestCase
{
    private function login(string $pin = '2345'): string
    {
        return $this->postJson('/api/v1/auth/login', ['pin' => $pin, 'device_name' => 'Test phone'])->assertOk()->assertJsonPath('staff.name', 'James')->json('token');
    }

    private function as(string $token)
    {
        return $this->withToken($token);
    }

    public function test_pin_signs_in_to_a_token_that_is_stored_hashed(): void
    {
        $t = $this->login();
        $this->assertStringStartsWith('pt_', $t);
        $this->assertDatabaseMissing('staff_tokens', ['token_hash' => $t]);
        $this->as($t)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('staff.name', 'James');
        $this->as($t)->getJson('/api/v1/permissions/me')->assertOk()->assertJsonPath('role', 'server');
    }

    public function test_wrong_pin_is_refused_and_repeated_failures_lock_out(): void
    {
        config(['pos.login_max_attempts' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', ['pin' => '9999'])->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/login', ['pin' => '2345'])->assertStatus(429)->assertJsonPath('code', 'LOCKED');
    }

    public function test_no_token_a_bad_token_and_a_cookie_session_do_not_work_on_v1(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->withToken('pt_nonsense')->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('code', 'TOKEN_INVALID');
        $this->withToken('xx_notours')->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_clocking_out_kills_the_token(): void
    {
        $t = $this->login();
        AttendanceSession::where('staff_id', Staff::where('name', 'James')->value('id'))->get()->each(fn ($a) => $a->forceFill(['clock_out_at' => now()])->save());
        $this->as($t)->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('code', 'ATTENDANCE_REQUIRED');
        $this->as($t)->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('code', 'TOKEN_INVALID');   // revoked, not just refused once
    }

    public function test_logout_revokes_and_a_not_clocked_in_person_cannot_sign_in(): void
    {
        $t = $this->login();
        $this->as($t)->postJson('/api/v1/auth/logout')->assertOk();
        $this->as($t)->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('code', 'TOKEN_INVALID');
        AttendanceSession::query()->update(['clock_out_at' => now()]);
        $this->flushHeaders();   // the revoked bearer would otherwise ride along
        $this->postJson('/api/v1/auth/login', ['pin' => '2345'])->assertStatus(403)->assertJsonPath('code', 'ATTENDANCE_REQUIRED');
    }

    public function test_a_waiter_takes_an_order_with_a_token_like_at_the_till(): void
    {
        $t = $this->login();
        $table = RestaurantTable::first()->id;
        $id = $this->as($t)->withHeader('Idempotency-Key', 'o1')->postJson('/api/v1/orders/open', ['table_id' => $table, 'guest_count' => 2])->assertOk()->json('order_id');
        $order = Order::findOrFail($id);
        $this->assertSame(Staff::where('name', 'James')->value('id'), (int) $order->waiter_id);
        $item = \App\Models\Catalog\Item::where('is_active', true)->firstOrFail();
        $this->as($t)->withHeader('Idempotency-Key', 'a1')->postJson("/api/v1/orders/$id/items", ['item_id' => $item->id, 'revision' => $order->revision])->assertOk();
        $this->as($t)->getJson("/api/v1/orders/$id")->assertOk()->assertJsonCount(1, 'order.items');
        $this->as($t)->getJson('/api/v1/catalog/menu')->assertOk();
        $this->as($t)->getJson('/api/v1/tables/floorplan')->assertOk();
        // v1 needs no CSRF token and starts no cookie session
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_permissions_still_apply_on_v1(): void
    {
        $t = $this->login();
        $this->as($t)->getJson('/api/v1/tools')->assertStatus(403);                 // a server cannot manage devices
        $this->as($t)->postJson('/api/v1/hub/pair-code', ['kind' => 'waiter'])->assertStatus(403);
    }

    public function test_lan_phone_needs_both_its_device_token_and_a_bearer(): void
    {
        $dev = \App\Services\Hub\Pairing::redeem(\App\Services\Hub\Pairing::newCode('waiter', null), 'Phone', '192.168.1.40')['token'];
        $lan = ['REMOTE_ADDR' => '192.168.1.40'];
        $this->withServerVariables($lan)->postJson('/api/v1/auth/login', ['pin' => '2345'])->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
        $t = $this->withServerVariables($lan)->withHeader('X-Device-Token', $dev)->postJson('/api/v1/auth/login', ['pin' => '2345'])->assertOk()->json('token');
        $this->withServerVariables($lan)->withHeader('X-Device-Token', $dev)->withToken($t)->getJson('/api/v1/auth/me')->assertOk();
        $this->flushHeaders();   // headers set with withHeader() stay for the rest of the test
        $this->withServerVariables($lan)->withToken($t)->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('code', 'DEVICE_NOT_PAIRED');
    }

    // ---------------------------------------------------------------- notifications and push

    private function subscription(string $endpoint = 'https://push.example.com/send/abc'): array
    {
        $k = WebPush::newKeyPair();

        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => $k['public'], 'auth' => WebPush::b64(random_bytes(16))]];
    }

    public function test_notifications_are_listed_polled_and_marked_read(): void
    {
        $t = $this->login();
        $jamesId = (int) Staff::where('name', 'James')->value('id');
        $a = Notifier::toStaff($jamesId, 'item.ready', 'Chips is ready', 'Table 1', ['order_id' => 5]);
        Notifier::toStaff((int) Staff::where('name', 'Lily')->value('id'), 'item.ready', 'Not yours');
        $r = $this->as($t)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('unread', 1);
        $this->assertSame('Chips is ready', $r->json('notifications.0.title'));
        $this->as($t)->getJson("/api/v1/notifications?after=$a")->assertOk()->assertJsonCount(0, 'notifications');
        $this->as($t)->postJson('/api/v1/notifications/read')->assertOk();
        $this->as($t)->getJson('/api/v1/notifications')->assertJsonPath('unread', 0);
    }

    public function test_push_is_sent_encrypted_to_subscribed_phones_and_dead_subscriptions_are_dropped(): void
    {
        $t = $this->login();
        $this->as($t)->getJson('/api/v1/push/key')->assertOk()->assertJsonPath('public_key', Notifier::vapid()['public']);
        $this->as($t)->postJson('/api/v1/push/subscribe', $this->subscription('https://push.example.com/live'))->assertOk();
        $this->as($t)->postJson('/api/v1/push/subscribe', $this->subscription('https://push.example.com/dead'))->assertOk();
        $this->as($t)->postJson('/api/v1/push/subscribe', ['endpoint' => 'http://insecure.example.com/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertStatus(422);
        $this->fakeHttp(['https://push.example.com/dead' => Http::response('', 410), 'https://push.example.com/*' => Http::response('', 201)]);
        Notifier::toStaff((int) Staff::where('name', 'James')->value('id'), 'item.ready', 'Soup is ready', 'Table 2');
        Http::assertSent(fn ($r) => $r->url() === 'https://push.example.com/live' && str_starts_with($r->header('Authorization')[0], 'vapid t=') && $r->header('Content-Encoding')[0] === 'aes128gcm' && strlen($r->body()) > 100);
        $this->assertSame(1, DB::table('push_subscriptions')->count());
    }

    public function test_a_push_failure_never_breaks_the_caller(): void
    {
        $t = $this->login();
        $this->as($t)->postJson('/api/v1/push/subscribe', $this->subscription())->assertOk();
        $this->fakeHttp(fn () => throw new \Illuminate\Http\Client\ConnectionException('offline'));
        $id = Notifier::toStaff((int) Staff::where('name', 'James')->value('id'), 'item.ready', 'Pasta is ready');
        $this->assertDatabaseHas('staff_notifications', ['id' => $id]);
    }

    public function test_kitchen_marking_an_item_ready_notifies_that_orders_waiter(): void
    {
        $t = $this->login();
        $table = RestaurantTable::first()->id;
        $id = $this->as($t)->withHeader('Idempotency-Key', 'o2')->postJson('/api/v1/orders/open', ['table_id' => $table, 'guest_count' => 1])->json('order_id');
        $item = \App\Models\Catalog\Item::where('is_active', true)->firstOrFail();
        $this->as($t)->withHeader('Idempotency-Key', 'a2')->postJson("/api/v1/orders/$id/items", ['item_id' => $item->id, 'revision' => Order::find($id)->revision])->assertOk();
        $this->as($t)->withHeader('Idempotency-Key', 'f2')->postJson("/api/v1/orders/$id/fire", ['revision' => Order::find($id)->revision])->assertOk();
        $line = \App\Models\OrderItem::where('order_id', $id)->where('is_modifier', false)->firstOrFail();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => 'k1'])->postJson("/api/kitchen/items/{$line->id}/status", ['status' => 'ready'])->assertOk();
        $this->as($t)->getJson('/api/v1/notifications')->assertJsonPath('notifications.0.kind', 'item.ready')->assertJsonPath('notifications.0.data.order_id', $id);
    }
}
