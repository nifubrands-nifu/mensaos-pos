<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Services\Orders\ServiceRules;
use App\Services\Sync\SyncConfig;
use App\Services\Sync\SyncState;

/** Courses are a per-site Back Office setting (off by default); Send always works; a course is fired per guest. */
class CourseSettingTest extends PosApiTestCase
{
    private int $order;

    private function open(int $guests = 2): void
    {
        $this->order = $this->signIn('Kerry')->postJson('/api/orders/open', ['table_id' => RestaurantTable::first()->id, 'guest_count' => $guests])->assertOk()->json('order_id');
    }

    private function orderCall(string $method, string $path, array $body = [])
    {
        return $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('c', true)])
            ->json($method, "/api/orders/{$this->order}$path", $body + ['revision' => Order::findOrFail($this->order)->revision]);
    }

    private function add(string $sku, int $guest, array $extra = [])
    {
        return $this->orderCall('POST', '/items', ['item_id' => Item::where('sku', $sku)->firstOrFail()->id, 'guest' => $guest] + $extra)->assertOk();
    }

    private function lineStatus(string $name): ?string
    {
        return OrderItem::where('order_id', $this->order)->where('name', 'like', "%$name%")->value('status');
    }

    private function backOffice(array $rule): void
    {
        $row = ['code' => 'SVC', 'name' => 'Service', 'data' => $rule, 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['service_setting' => [$row]]]);
        SyncConfig::forget();
    }

    public function test_courses_are_off_by_default_and_send_sends_everything(): void
    {
        $this->assertFalse(ServiceRules::coursesOn());
        $this->open();
        $this->add('craft-ale', 1);
        $this->add('lemon-cake', 2);   // a dessert by default, but there are no courses here
        $r = $this->orderCall('POST', '/fire')->assertOk();
        $this->assertNull($r->json('order.courses'));
        $this->assertSame('queued', $this->lineStatus('Lemon Cake'));
        $this->assertSame('queued', $this->lineStatus('Craft'));
        $this->orderCall('POST', '/fire-course', ['course_no' => 2])->assertStatus(422)->assertJsonPath('code', 'COURSES_NOT_AVAILABLE');
    }

    public function test_the_back_office_switches_courses_on_for_the_site(): void
    {
        $this->backOffice(['use_courses' => true]);
        $this->assertTrue(ServiceRules::coursesOn());
        $this->open();
        $r = $this->add('lemon-cake', 1, ['course_no' => 3]);
        $this->assertNotNull($r->json('order.courses'));
        $this->assertSame(3, $r->json('order.items.0.course_no'));
    }

    public function test_each_guest_has_their_own_course_fired(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open();
        $this->add('craft-ale', 1);                              // guest 1 starts with a drink
        $this->add('coleslaw', 1, ['course_no' => 2]);
        $this->add('lemon-cake', 2, ['course_no' => 3]);         // guest 2 only wants dessert
        $this->orderCall('POST', '/fire')->assertOk();                // the first course goes out for everyone
        $this->assertSame('new', $this->lineStatus('Coleslaw'));

        $r = $this->orderCall('POST', '/fire-course', ['course_no' => 2, 'guest' => 1])->assertOk();
        $this->assertSame('queued', $this->lineStatus('Coleslaw'));
        $this->assertSame('new', $this->lineStatus('Lemon Cake'));   // guest 2's dessert still waits
        $this->assertEquals(['1' => 2], $r->json('order.courses.fired_by_guest'));

        $this->orderCall('POST', '/fire-next-course', ['guest' => 2])->assertOk();
        $this->assertSame('queued', $this->lineStatus('Lemon Cake'));
        $this->orderCall('POST', '/fire-next-course', ['guest' => 2])->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_SEND');
    }

    public function test_firing_for_the_whole_table_moves_every_guest(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open();
        $this->add('craft-ale', 1);
        $this->add('coleslaw', 1, ['course_no' => 2]);
        $this->add('coleslaw', 2, ['course_no' => 2]);
        $this->orderCall('POST', '/fire')->assertOk();
        $this->orderCall('POST', '/fire-course', ['course_no' => 2])->assertOk();
        $this->assertSame(0, OrderItem::where('order_id', $this->order)->where('is_modifier', false)->where('status', 'new')->count());
    }
}
