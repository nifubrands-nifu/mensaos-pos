<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** The kitchen and dispatch screens open without a sign-in; every change needs the person's own code and the right to do it. */
class StationTest extends PosApiTestCase
{
    private function sent(): int
    {
        $o = $this->signIn('James')->postJson('/api/tabs/create', ['tab_name' => 'kds', 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('James')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('James')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        return $o;
    }

    private function line(int $o): OrderItem
    {
        return OrderItem::where('order_id', $o)->where('is_modifier', false)->firstOrFail();
    }

    private function pin(string $name, string $pin): void
    {
        DB::table('staff')->where('id', $this->staff($name)->id)->update(['pin_hash' => Hash::make($pin)]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->pin('Kerry', '4821');   // manager and chef
        $this->pin('James', '7390');   // server
    }

    private function send(string $url, array $body)
    {
        return $this->postJson($url, $body);
    }

    public function test_anyone_can_watch_the_board_without_signing_in(): void
    {
        $o = $this->sent();
        $r = $this->getJson('/api/station/board')->assertOk();
        $this->assertNotEmpty($r->json('tickets'));
        $this->assertNotNull($o);
        $this->signOut()->getJson('/api/kitchen/board')->assertStatus(401);
    }

    public function test_the_open_screen_can_be_switched_off(): void
    {
        config(['pos.kitchen.open_station' => false]);
        $this->getJson('/api/station/board')->assertStatus(403)->assertJsonPath('code', 'STATION_CLOSED');
    }

    public function test_staging_needs_a_code_and_moves_the_item_on_as_that_chef(): void
    {
        $o = $this->sent();
        $l = $this->line($o)->id;
        $this->send("/api/station/items/$l/status", ['status' => 'cooking'])->assertStatus(401);
        $this->send("/api/station/items/$l/status", ['status' => 'cooking', 'code' => '0000'])->assertStatus(401)->assertJsonPath('code', 'CODE_INVALID');
        $this->assertSame('queued', $this->line($o)->status);

        $this->send("/api/station/items/$l/status", ['status' => 'cooking', 'code' => '4821'])->assertOk()->assertJsonPath('by', 'Kerry');
        $this->assertSame('cooking', $this->line($o)->status);
        $this->assertSame($this->staff('Kerry')->id, $this->line($o)->chef_id);

        $this->send("/api/station/items/$l/status", ['status' => 'ready'])->assertStatus(401);   // every stage asks again
        $this->send("/api/station/items/$l/status", ['status' => 'ready', 'code' => '4821'])->assertOk();
        $this->assertContains($this->line($o)->status, ['ready', 'served']);   // served at once when no dispatch screen is in use
    }

    public function test_a_server_cannot_stage_or_dispatch_without_the_right(): void
    {
        $o = $this->sent();
        $l = $this->line($o)->id;
        $this->send("/api/station/items/$l/status", ['status' => 'cooking', 'code' => '7390'])->assertStatus(403)->assertJsonPath('code', 'NOT_ALLOWED');
        OrderItem::where('id', $l)->update(['status' => 'ready']);
        $this->send("/api/station/items/serve", ['item_ids' => [$l], 'code' => '7390'])->assertStatus(403);
        $this->assertSame('ready', $this->line($o)->status);
    }

    public function test_a_server_given_dispatch_rights_can_serve_but_still_cannot_cook(): void
    {
        $o = $this->sent();
        $l = $this->line($o)->id;
        DB::table('staff_permissions')->insert(['staff_id' => $this->staff('James')->id, 'permission_code' => 'KITCHEN_DISPATCH']);
        OrderItem::where('id', $l)->update(['status' => 'ready']);
        $this->send("/api/station/items/$l/status", ['status' => 'cooking', 'code' => '7390'])->assertStatus(403);
        $this->send('/api/station/items/serve', ['item_ids' => [$l], 'code' => '7390'])->assertOk()->assertJsonPath('by', 'James');
        $this->assertSame('served', $this->line($o)->status);
    }

    public function test_chefs_dispatch_automatically(): void
    {
        $o = $this->sent();
        $l = $this->line($o)->id;
        OrderItem::where('id', $l)->update(['status' => 'ready']);
        $this->send('/api/station/items/serve', ['item_ids' => [$l], 'code' => '4821'])->assertOk();
        $this->assertSame('served', $this->line($o)->status);
    }

    public function test_the_signed_in_serve_routes_also_check_the_dispatch_right(): void
    {
        $o = $this->sent();
        $l = $this->line($o)->id;
        OrderItem::where('id', $l)->update(['status' => 'ready']);
        $this->signIn('James')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson('/api/kitchen/items/serve', ['item_ids' => [$l]])->assertStatus(403);
    }

    public function test_repeated_wrong_codes_lock_the_screen_for_a_while(): void
    {
        $o = $this->sent();
        $l = $this->line($o)->id;
        for ($i = 0; $i < (int) config('pos.login_max_attempts', 5); $i++) {
            $this->send("/api/station/items/$l/status", ['status' => 'cooking', 'code' => '1111'])->assertStatus(401);
        }
        $this->send("/api/station/items/$l/status", ['status' => 'cooking', 'code' => '4821'])->assertStatus(429);
    }
}
