<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Device;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\RestaurantTable;
use App\Services\Devices\Transport;
use Illuminate\Support\Facades\Process;

/** Item-attached comments, kitchen bump modes, course firing from the kitchen, table colours and the printer list. */
class KitchenCoursesCommentsTest extends PosApiTestCase
{
    private int $order;

    private function open(string $type = 'tab', string $as = 'Kerry'): void
    {
        $r = $this->signIn($as);
        if ($type === 'table') {
            $res = $r->postJson('/api/orders/open', ['table_id' => RestaurantTable::first()->id, 'guest_count' => 2])->assertOk();
        } else {
            $res = $r->postJson('/api/tabs/create', ['tab_name' => 'k'])->assertOk();
        }
        $this->order = $res->json('order_id');
    }

    private function h_call(string $method, string $path, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])
            ->json($method, "/api/orders/{$this->order}$path", $body + ['revision' => Order::findOrFail($this->order)->revision]);
    }

    private function add(string $sku, array $extra = []): int
    {
        $this->h_call('POST', '/items', ['item_id' => Item::where('sku', $sku)->firstOrFail()->id] + $extra)->assertOk();

        return (int) OrderItem::where('order_id', $this->order)->where('is_comment', false)->where('is_modifier', false)->orderByDesc('id')->value('id');
    }

    private function kitchen(string $method, string $url, array $body = [])
    {
        return $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    // ------------------------------------------------------------ comments belong to items

    public function test_a_comment_attaches_to_its_item_and_is_deleted_with_it(): void
    {
        $this->open();
        $line = $this->add('lemon-cake');
        $other = $this->add('coleslaw');
        $this->h_call('POST', '/comments', ['text' => 'no nuts', 'item_id' => $line])->assertOk()->assertOk();
        $this->assertTrue(collect($this->getJson("/api/orders/{$this->order}")->json('order.items'))->contains('is_comment', true));

        $note = OrderItem::where('is_comment', true)->firstOrFail();
        $this->assertSame($line, $note->parent_id);
        $this->assertSame('1', (string) $note->guest_number);
        $this->assertSame('8.00', $this->signIn('Kerry')->getJson("/api/orders/{$this->order}/totals")->json('totals.subtotal'));

        $this->h_call('DELETE', "/items/$line")->assertOk();
        $this->assertSame(0, OrderItem::where('is_comment', true)->count(), 'the note went with its item');
        $this->assertNotNull(OrderItem::find($other));
    }

    public function test_a_note_cannot_go_on_an_item_that_was_already_sent(): void
    {
        $this->open();
        $line = $this->add('lemon-cake');
        $this->h_call('POST', '/fire')->assertOk();
        $this->h_call('POST', '/comments', ['text' => 'late', 'item_id' => $line])->assertStatus(409)->assertJsonPath('code', 'ITEM_LOCKED');
        $this->h_call('POST', '/comments', ['text' => 'late', 'item_id' => 999999])->assertStatus(404);
    }

    public function test_the_note_travels_with_its_item_to_the_kitchen_ticket_and_the_printer(): void
    {
        $net = new class implements Transport
        {
            public array $sent = [];

            public function send(string $host, int $port, string $bytes, float $timeout): void
            {
                $this->sent[] = $bytes;
            }

            public function probe(string $host, int $port, float $timeout): bool
            {
                return true;
            }
        };
        $this->app->instance(Transport::class, $net);
        $id = $this->kitchen('POST', '/api/tools/devices', ['name' => 'Kitchen', 'type' => 'printer', 'host' => '10.0.0.5', 'port' => 9100])->assertOk()->json('device.id');
        $this->kitchen('PUT', '/api/tools/roles/kitchen_printer', ['device_id' => $id])->assertOk();

        $this->open();
        $line = $this->add('lemon-cake');
        $this->h_call('POST', '/comments', ['text' => 'extra cream', 'item_id' => $line])->assertOk();
        $this->h_call('POST', '/fire')->assertOk();

        $job = PrintJob::where('order_id', $this->order)->firstOrFail();
        $this->assertSame(['extra cream'], $job->payload['lines'][0]['notes']);
        $this->assertCount(1, $job->payload['lines'], 'the note is not a line of its own');
        $this->assertStringContainsString('NOTE: extra cream', $net->sent[0]);

        $ticket = collect($this->kitchen('GET', '/api/kitchen/board')->json('tickets'))->firstWhere('order_id', $this->order);
        $this->assertSame(['extra cream'], $ticket['items'][0]['notes']);
        $this->assertSame([], $ticket['notes']);
    }

    // ------------------------------------------------------------ kitchen bump modes

    private function twoTicketOrder(): array
    {
        $this->open();
        $a = $this->add('lemon-cake');
        $b = $this->add('coleslaw');
        $this->h_call('POST', '/fire')->assertOk();
        $c = $this->add('craft-ale');
        $this->h_call('POST', '/fire')->assertOk();

        return [$a, $b, $c];
    }

    public function test_the_kitchen_can_bump_one_item_selected_items_or_the_whole_order(): void
    {
        [$a, $b, $c] = $this->twoTicketOrder();

        $this->kitchen('POST', '/api/kitchen/items/bump', ['item_ids' => [$a]])->assertOk()->assertJsonPath('bumped', 1);
        $this->assertSame('served', OrderItem::find($a)->status);
        $this->assertSame('queued', OrderItem::find($b)->status);

        $this->kitchen('POST', '/api/kitchen/items/bump', ['item_ids' => [$b, $c]])->assertOk()->assertJsonPath('bumped', 2);
        $this->assertSame(['served', 'served'], [OrderItem::find($b)->status, OrderItem::find($c)->status]);
        $this->assertSame([], $this->kitchen('GET', '/api/kitchen/board')->json('tickets'));
    }

    public function test_bumping_the_whole_order_closes_every_ticket_of_it(): void
    {
        [$a, $b, $c] = $this->twoTicketOrder();
        $this->kitchen('POST', "/api/kitchen/orders/{$this->order}/bump")->assertOk()->assertJsonPath('tickets', 2);
        $this->assertSame(0, OrderItem::where('order_id', $this->order)->where('status', '!=', 'served')->count());
        $this->assertSame(2, PrintJob::where('order_id', $this->order)->whereNotNull('bumped_at')->count());
        $this->kitchen('POST', "/api/kitchen/orders/{$this->order}/bump")->assertStatus(404);
    }

    public function test_an_empty_selection_is_refused(): void
    {
        $this->kitchen('POST', '/api/kitchen/items/bump', ['item_ids' => []])->assertStatus(422);
    }

    // ------------------------------------------------------------ course firing

    public function test_a_waiter_can_fire_a_chosen_course_and_the_kitchen_sees_the_rest_as_waiting(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open('table');
        $this->add('craft-ale');                                // course 1
        $this->add('coleslaw', ['course_no' => 2]);
        $this->add('lemon-cake', ['course_no' => 3]);
        $this->h_call('POST', '/fire')->assertOk();               // course 1 only

        $held = $this->kitchen('GET', '/api/kitchen/board')->json('held');
        $this->assertSame([2, 3], array_column($held, 'course_no'));
        $this->assertSame(1, $held[0]['count']);

        $this->h_call('POST', '/fire-course', ['course_no' => 2])->assertOk();
        $this->assertSame('queued', OrderItem::where('name', 'like', '%Coleslaw%')->value('status'));
        $this->assertSame('new', OrderItem::where('name', 'Lemon Cake')->value('status'));
        $this->h_call('POST', '/fire-course', ['course_no' => 2])->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_SEND');
    }

    public function test_the_kitchen_can_fire_a_waiting_course(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open('table');
        $this->add('craft-ale');
        $this->add('lemon-cake', ['course_no' => 3]);
        $this->h_call('POST', '/fire')->assertOk();

        $this->kitchen('POST', "/api/kitchen/orders/{$this->order}/fire-course", ['course_no' => 3])->assertOk();
        $this->assertSame('queued', OrderItem::where('name', 'Lemon Cake')->value('status'));
        $this->assertSame(2, PrintJob::where('order_id', $this->order)->count());
        $this->assertSame([], $this->kitchen('GET', '/api/kitchen/board')->json('held'));
        $this->assertDatabaseHas('audit_log', ['event_type' => 'course_fired']);
        $this->kitchen('POST', "/api/kitchen/orders/{$this->order}/fire-course", ['course_no' => 3])->assertStatus(422);
    }

    public function test_courses_cannot_be_fired_on_a_tab(): void
    {
        config(['pos.courses.enabled' => true]);
        $this->open('tab');
        $this->add('lemon-cake');
        $this->h_call('POST', '/fire-course', ['course_no' => 2])->assertStatus(422)->assertJsonPath('code', 'COURSES_NOT_AVAILABLE');
    }

    // ------------------------------------------------------------ table colours

    private function tone(): ?string
    {
        $tables = collect($this->signIn('Kerry')->getJson('/api/tables/floorplan')->json('sections'))->pluck('tables')->flatten(1);

        return $tables->firstWhere('id', RestaurantTable::first()->id)['tone'];
    }

    public function test_the_table_turns_gold_when_the_bill_prints_and_green_when_the_kitchen_bumps(): void
    {
        $this->open('table');
        $this->add('lemon-cake');
        $this->h_call('POST', '/fire')->assertOk();
        $this->assertNull($this->tone());

        $this->h_call('POST', '/guest-bill', [])->assertOk();
        $this->assertSame('gold', $this->tone());

        $this->travel(5)->seconds();
        $this->kitchen('POST', "/api/kitchen/orders/{$this->order}/bump")->assertOk();
        $this->assertSame('green', $this->tone());
    }

    public function test_bumping_first_turns_the_table_green_and_a_later_bill_makes_it_gold(): void
    {
        $this->open('table');
        $this->add('lemon-cake');
        $this->h_call('POST', '/fire')->assertOk();
        $this->kitchen('POST', "/api/kitchen/orders/{$this->order}/bump")->assertOk();
        $this->assertSame('green', $this->tone());

        $this->travel(5)->seconds();
        $this->h_call('POST', '/guest-bill', [])->assertOk();
        $this->assertSame('gold', $this->tone());

        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])
            ->postJson("/api/orders/{$this->order}/guest-bill/void", ['revision' => Order::find($this->order)->revision, 'reason' => 'oops'])->assertOk();
        $this->assertSame('green', $this->tone());
    }

    // ------------------------------------------------------------ printer list

    public function test_printers_installed_on_the_machine_are_listed_and_can_be_added_and_assigned(): void
    {
        Process::fake([
            'lpstat -r' => Process::result('scheduler is running'),
            'lpstat -e' => Process::result("Kitchen_EPSON\nFront_Desk\n"),
            'lpstat -p *' => Process::result('printer Kitchen_EPSON is idle.  enabled since today'),
            'lp *' => Process::result('request id is Kitchen_EPSON-1 (1 file(s))'),
        ]);

        $list = $this->kitchen('GET', '/api/tools/printers')->assertOk()->json('system_printers');
        $this->assertTrue($list['available']);
        $this->assertSame(['Front_Desk', 'Kitchen_EPSON'], $list['queues']);

        $id = $this->kitchen('POST', '/api/tools/devices', ['name' => 'Kitchen', 'type' => 'printer', 'driver' => 'cups', 'settings' => ['queue' => 'Kitchen_EPSON']])
            ->assertOk()->json('device.id');
        $this->assertSame(['Front_Desk'], $this->kitchen('GET', '/api/tools/printers')->json('system_printers.queues'), 'an added printer leaves the list');
        $this->kitchen('PUT', '/api/tools/roles/kitchen_printer', ['device_id' => $id])->assertOk();
        $this->kitchen('POST', "/api/tools/devices/$id/test")->assertOk()->assertJsonPath('test.ok', true);

        $this->open();
        $this->add('lemon-cake');
        $this->h_call('POST', '/fire')->assertOk();
        $this->assertSame('printed', PrintJob::where('order_id', $this->order)->value('status'));
        Process::assertRan(fn ($p) => str_contains(is_array($p->command) ? implode(' ', $p->command) : $p->command, 'lp -d Kitchen_EPSON -o raw'));
    }

    public function test_a_bad_queue_name_is_refused_and_a_missing_cups_means_an_empty_list(): void
    {
        $this->kitchen('POST', '/api/tools/devices', ['name' => 'X', 'type' => 'printer', 'driver' => 'cups', 'settings' => ['queue' => 'bad name; rm -rf']])->assertStatus(422);
        $this->kitchen('POST', '/api/tools/devices', ['name' => 'X', 'type' => 'printer', 'driver' => 'cups'])->assertStatus(422);

        Process::fake(['lpstat *' => Process::result('', 'lpstat: Bad file descriptor', 1)]);
        $list = $this->kitchen('GET', '/api/tools/printers')->assertOk()->json('system_printers');
        $this->assertSame(['available' => false, 'windows' => false, 'queues' => []], $list);
        $this->assertSame(0, Device::count());
    }
}
