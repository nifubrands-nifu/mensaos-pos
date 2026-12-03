<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Shelf\ShelfLife;
use App\Services\Sync\SyncConfig;
use App\Services\Sync\SyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Storage (shelf-life) control: batches, countdown, write-off, 15 minute correction, FIFO sales, void behaviour, reports. */
class ShelfLifeTest extends PosApiTestCase
{
    private int $cake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cake = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => [
            'shelf_item' => [['code' => 'lemon-cake', 'name' => 'Lemon cake', 'data' => ['short_name' => 'Cake', 'shelf_life_minutes' => 60, 'position' => 1], 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null]],
            'shelf_setting' => [['code' => 'S1', 'name' => 'Rules', 'data' => ['columns' => 3, 'show_stock_to_cashier' => true, 'edit_window_minutes' => 15, 'risky_after_minutes' => 5], 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null]],
        ]]);
        SyncConfig::forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function kds(string $path, array $b = [], string $code = '1234')
    {
        return $this->postJson("/api/station/kds/shelf/$path", $b + ['code' => $code]);
    }

    private function line(float $qty): OrderItem
    {
        $o = $this->signIn('James')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson('/api/delivery', ['customer_name' => 'Joy', 'customer_phone' => '0711222333', 'address' => 'Rd 5'])->json('order_id');
        $line = OrderItem::create(['order_id' => $o, 'item_id' => $this->cake, 'name' => 'Lemon cake', 'qty' => $qty, 'unit_price' => 5, 'status' => 'queued']);

        return $line;
    }

    public function test_cooking_registers_a_batch_with_its_expiry_and_the_screen_counts_down(): void
    {
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 10])->assertOk();
        $d = $this->getJson('/api/station/kds/data/shelf')->assertOk()->assertJsonPath('columns', 3)->json('dishes.0');
        $this->assertSame(10.0, (float) $d['portions']);
        $this->assertSame('fresh', $d['status']);
        $this->assertEqualsWithDelta(3600, $d['seconds_left'], 5);
    }

    public function test_a_batch_that_has_run_out_of_time_shows_expired(): void
    {
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 4])->assertOk();
        Carbon::setTestNow(now()->addMinutes(61));
        $d = $this->getJson('/api/station/kds/data/shelf')->json('dishes.0');
        $this->assertSame('expired', $d['status']);
        $this->assertLessThan(0, $d['seconds_left']);
        $this->assertSame(4.0, (float) $d['expired']);
        $this->assertSame(0.0, (float) $d['portions']);
    }

    public function test_writing_off_cannot_exceed_the_balance_and_all_can_be_written_off_at_once(): void
    {
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 5])->assertOk();
        $this->kds('writeoff', ['item_id' => $this->cake, 'qty' => 6])->assertStatus(422)->assertJsonPath('code', 'STOCK_EXCEEDED');
        $this->kds('writeoff', ['item_id' => $this->cake, 'qty' => 2, 'reason' => 'Dropped'])->assertOk();
        $this->assertSame(3.0, (float) DB::table('shelf_batches')->sum('remaining'));
        $this->kds('writeoff', ['all' => true])->assertOk();
        $this->assertSame(0.0, (float) DB::table('shelf_batches')->sum('remaining'));
    }

    public function test_cooking_and_writing_off_need_their_own_rights(): void
    {
        DB::table('staff_permissions')->where('staff_id', $this->staff('Kerry')->id)->where('permission_code', 'SHELF_WRITEOFF')->delete();
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 5])->assertOk();
        $this->kds('writeoff', ['item_id' => $this->cake, 'qty' => 1])->assertStatus(403);
    }

    public function test_only_the_last_operation_can_be_corrected_and_only_within_the_window(): void
    {
        $e = $this->kds('cook', ['item_id' => $this->cake, 'qty' => 10])->json('event_id');
        $this->kds('edit', ['event_id' => $e, 'qty' => 8])->assertOk();
        $this->assertSame(8.0, (float) DB::table('shelf_batches')->sum('remaining'));
        $this->kds('edit', ['event_id' => $e, 'qty' => 7])->assertStatus(409)->assertJsonPath('code', 'NOT_LAST');   // once

        $e2 = $this->kds('cook', ['item_id' => $this->cake, 'qty' => 2])->json('event_id');
        Carbon::setTestNow(now()->addMinutes(16));
        $this->kds('edit', ['event_id' => $e2, 'qty' => 3])->assertStatus(409)->assertJsonPath('code', 'EDIT_WINDOW_PASSED');
    }

    public function test_a_correction_more_than_five_minutes_later_is_reported_as_risky(): void
    {
        $e = $this->kds('cook', ['item_id' => $this->cake, 'qty' => 10])->json('event_id');
        Carbon::setTestNow(now()->addMinutes(7));
        $this->kds('edit', ['event_id' => $e, 'qty' => 12])->assertOk();
        $r = $this->kds('report', ['from' => now()->toDateString(), 'to' => now()->toDateString()])->assertOk();
        $this->assertCount(1, $r->json('risky'));
        $this->assertEquals(2.0, $r->json('risky.0.difference'));
    }

    public function test_sales_run_down_the_oldest_batch_first_and_an_expired_sale_is_recorded(): void
    {
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 3])->assertOk();
        Carbon::setTestNow(now()->addMinutes(30));
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 5])->assertOk();
        (new ShelfLife)->sold($this->line(4));   // 3 from the oldest, 1 from the next
        $left = DB::table('shelf_batches')->orderBy('id')->pluck('remaining')->map(fn ($x) => (float) $x)->all();
        $this->assertSame([0.0, 4.0], $left);
        $this->assertSame(0, DB::table('shelf_events')->where('type', 'sold_expired')->count());

        Carbon::setTestNow(now()->addMinutes(61));   // the second batch is now past its hour
        (new ShelfLife)->sold($this->line(1));
        $ev = DB::table('shelf_events')->where('type', 'sold_expired')->first();
        $this->assertNotNull($ev);
        $this->assertGreaterThan(0, (int) json_decode($ev->meta, true)['expired_for_min']);
    }

    public function test_deleting_a_sent_dish_without_write_off_puts_it_back_and_a_retry_does_not_double_count(): void
    {
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 6])->assertOk();
        $line = $this->line(2);
        $sl = new ShelfLife;
        $sl->sold($line);
        $sl->sold($line);   // a retry
        $this->assertSame(4.0, (float) DB::table('shelf_batches')->sum('remaining'));
        $sl->returned($line);
        $sl->returned($line);
        $this->assertSame(6.0, (float) DB::table('shelf_batches')->sum('remaining'));
    }

    public function test_cashiers_see_portions_left_when_the_back_office_allows_it(): void
    {
        $this->kds('cook', ['item_id' => $this->cake, 'qty' => 7])->assertOk();
        $this->assertSame(7.0, (float) (ShelfLife::portionsForCashier()[$this->cake] ?? -1));
    }
}
