<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\TillShift;
use App\Services\Reports\ReportEngine;

/** Phase 17a: the reports screen and the report engine behind it. */
class ReportsTest extends PosApiTestCase
{
    private function h_call(int $orderId, string $method, string $path, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->json($method, "/api/orders/$orderId$path", $body + ['revision' => Order::findOrFail($orderId)->revision]);
    }

    /** A tab with the given items, fired and paid in cash. */
    private function sale(array $skus = ['lemon-cake'], string $as = 'Kerry'): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 2])->assertOk()->json('order_id');
        foreach ($skus as $sku) {
            $this->h_call($o, 'POST', '/items', ['item_id' => Item::where('sku', $sku)->firstOrFail()->id], $as)->assertOk();
        }
        $this->h_call($o, 'POST', '/fire', [], $as)->assertOk();
        $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);

        return $o;
    }

    private function report(string $key, array $q = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->getJson("/api/reports/run/$key?".http_build_query($q + ['scope' => 'today']));
    }

    private function body(string $key, array $q = [], string $as = 'Kerry'): array
    {
        return $this->report($key, $q, $as)->assertOk()->json('report');
    }

    // ------------------------------------------------------------ who can open what

    public function test_the_catalogue_lists_every_report_by_group_for_people_who_may_open_reports(): void
    {
        $r = $this->signIn('Kerry')->getJson('/api/reports/catalog')->assertOk();
        $keys = collect($r->json('reports'))->pluck('key')->all();
        foreach (array_keys(ReportEngine::catalog()) as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertSame(['overview', 'revenue', 'items', 'cash', 'people', 'control'], collect($r->json('groups'))->pluck('key')->all());
        $this->assertTrue($r->json('can_select_period'));
        $this->assertSame(['shift', 'today', 'yesterday', 'week', 'range'], array_keys($r->json('scopes')));
        $this->signIn('James')->getJson('/api/reports/catalog')->assertStatus(403);
        $this->report('overview', [], 'James')->assertStatus(403);
    }

    public function test_a_store_can_switch_reports_off_and_a_report_that_does_not_exist_is_a_clear_404(): void
    {
        config(['pos.reports.disabled' => ['staff_meals']]);
        $this->assertNotContains('staff_meals', collect($this->signIn('Kerry')->getJson('/api/reports/catalog')->json('reports'))->pluck('key')->all());
        $this->report('staff_meals')->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->report('nonsense')->assertStatus(404);
    }

    public function test_the_x_report_and_reports_menu_entries_lead_here_and_need_the_permission(): void
    {
        $a = config('pos.dashboard_actions');
        $this->assertSame('reports', $a['service.reports']['href']);
        $this->assertStringStartsWith('reports?report=shift_total', $a['cash.x_report']['href']);
        $this->assertSame('REPORTS_VIEW', $a['cash.x_report']['permission']);
        $this->get('/reports')->assertOk()->assertSee('/assets/js/pos-charts.js', false);
        $this->assertFileExists(public_path('assets/js/pos-charts.js'));
    }

    // ------------------------------------------------------------ periods

    public function test_a_period_is_checked_and_a_store_can_lock_reports_to_the_current_shift(): void
    {
        $this->sale();
        $this->report('overview', ['scope' => 'banana'])->assertStatus(422)->assertJsonPath('code', 'BAD_VALUE');
        $this->report('overview', ['scope' => 'range'])->assertStatus(422);
        $this->report('overview', ['scope' => 'range', 'from' => '2026-02-30', 'to' => '2026-03-01'])->assertStatus(422);
        $this->report('overview', ['scope' => 'range', 'from' => '2026-05-10', 'to' => '2026-05-01'])->assertStatus(422)->assertJsonPath('field', 'to');
        $this->report('overview', ['scope' => 'range', 'from' => '2026-01-01', 'to' => '2026-06-01'])->assertStatus(422);               // more than 92 days
        $this->report('overview', ['scope' => 'range', 'from' => now()->toDateString()])->assertOk();                                  // one day when "to" is left out
        $this->report('overview', ['scope' => 'shift', 'shift_id' => 99999])->assertStatus(409)->assertJsonPath('code', 'NO_SHIFT');

        config(['pos.reports.can_select_period' => false]);
        $this->report('overview', ['scope' => 'today'])->assertStatus(403)->assertJsonPath('code', 'PERIOD_LOCKED');
        $this->report('overview', ['scope' => 'shift', 'shift_id' => TillShift::value('id')])->assertStatus(403);
        $this->report('overview', ['scope' => 'shift'])->assertOk();
        $c = $this->signIn('Kerry')->getJson('/api/reports/catalog')->assertOk();
        $this->assertFalse($c->json('can_select_period'));
        $this->assertSame(['shift'], array_keys($c->json('scopes')));
    }

    public function test_without_an_open_shift_the_shift_view_says_so_and_other_periods_still_work(): void
    {
        $this->sale();
        TillShift::where('cashier_id', $this->staff('Kerry')->id)->update(['status' => 'closed', 'closed_at' => now()]);
        $this->report('overview', ['scope' => 'shift'])->assertStatus(409)->assertJsonPath('code', 'NO_SHIFT');
        $this->assertNull($this->signIn('Kerry')->getJson('/api/reports/catalog')->json('my_shift'));
        $this->assertSame('6.00', (string) number_format($this->body('revenue_by_type')['tables'][0]['totals']['net'], 2));
    }

    public function test_yesterday_is_empty_today_is_not_and_the_trading_day_start_moves_the_cut(): void
    {
        $this->sale();
        $this->assertFalse($this->body('overview', ['scope' => 'today'])['empty']);
        $this->assertTrue($this->body('overview', ['scope' => 'yesterday'])['empty']);
        $this->assertFalse($this->body('overview', ['scope' => 'week'])['empty']);
        // A trading day that starts at 23:59 still contains the present moment, and its window begins at 23:59.
        config(['pos.reports.business_day_start' => '23:59']);
        $today = $this->body('overview', ['scope' => 'today']);
        $this->assertFalse($today['empty']);
        $this->assertStringContainsString('T23:59:00', $today['scope']['from']);
    }

    // ------------------------------------------------------------ revenue

    public function test_revenue_by_type_nets_refunds_and_counts_orders(): void
    {
        $o = $this->sale(['lemon-cake']);
        $this->sale(['lemon-cake'], 'James');
        $p = Payment::where('order_id', $o)->firstOrFail();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => 'r1'])->postJson('/api/refunds', ['payment_id' => $p->id, 'amount' => 1, 'reason' => 'small refund'])->assertStatus(201);

        $r = $this->body('revenue_by_type');
        $t = $r['tables'][0];
        $this->assertSame(['name' => 'Total', 'orders' => 2, 'sales' => 12.0, 'refunds' => 1.0, 'net' => 11.0, 'share' => 100], $t['totals']);
        $this->assertSame('Cash', $t['rows'][0]['name']);
        $this->assertSame(11.0, $t['rows'][0]['net']);
        $this->assertSame(11.0, $r['kpis'][0]['value']);
        $this->assertSame('good', $r['kpis'][0]['tone']);
        $this->assertSame('doughnut', $r['charts'][0]['type']);
        $this->assertSame('041', $this->body('revenue_by_type', ['scope' => 'shift'])['code']);
        $this->assertSame('011', $r['code']);
        // The shift view only has this cashier's own payments.
        $mine = $this->body('revenue_by_type', ['scope' => 'shift']);
        $this->assertSame(5.0, $mine['tables'][0]['totals']['net']);                               // her 6.00 less her 1.00 refund; James's sale is on his own shift
        $this->assertSame(1, $mine['tables'][0]['totals']['orders']);
    }

    public function test_complimentary_house_payments_are_kept_out_of_revenue(): void
    {
        $o = $this->sale(['lemon-cake']);
        $this->sale(['classic-burger']);
        Payment::where('order_id', $o)->firstOrFail()->update(['plugin_id' => 'house-account', 'method' => 'house', 'tender_label' => 'Complimentary: Owner', 'meta' => ['kind' => 'complimentary']]);
        $r = $this->body('revenue_by_type');
        $net = $r['tables'][0]['totals']['net'];
        $this->assertGreaterThan(0, $net);
        $this->assertEquals((float) Payment::where('order_id', '!=', $o)->sum('amount'), $net + 0.0);   // only the paid order counts
        $this->assertSame('Without revenue (not counted above)', $r['tables'][1]['title']);
        $this->assertSame(6.0, $r['tables'][1]['rows'][0]['sales']);
        $this->assertSame(1, $r['tables'][0]['totals']['orders']);                                    // the free order is not a revenue order
        $items = $this->body('item_sales');
        $this->assertNotContains('Lemon Cake', array_column($items['tables'][0]['rows'], 'name'));    // free items are not sales...
        $off = $this->body('written_off');
        $this->assertSame('Without revenue', $off['tables'][0]['rows'][0]['reason']);                  // ...they are write-offs
        $this->assertSame(6.0, $off['tables'][0]['rows'][0]['value']);
    }

    public function test_revenue_per_hour_and_by_waiter_add_up_to_the_same_money(): void
    {
        $this->sale(['lemon-cake'], 'Kerry');
        $this->sale(['lemon-cake', 'lemon-cake'], 'James');
        $h = $this->body('revenue_per_hour');
        $this->assertSame(2, $h['tables'][0]['totals']['orders']);
        $this->assertSame(1, count($h['tables'][0]['rows']));
        $this->assertSame('bar', $h['charts'][0]['type']);
        $this->assertSame(18.0, round($h['tables'][0]['totals']['net'], 2));                          // no tax configured, so net = gross

        $w = $this->body('revenue_by_waiter');
        $this->assertSame(['James', 'Kerry'], array_column($w['tables'][0]['rows'], 'waiter'));       // highest first
        $this->assertSame(18.0, $w['tables'][0]['totals']['net']);
        $this->assertSame(2, $w['tables'][0]['totals']['bills']);
        $this->assertTrue($w['charts'][0]['stacked']);
        $detail = $this->body('revenue_by_waiter', ['by' => 'type']);
        $this->assertSame('Cash', $detail['tables'][0]['columns'][2]['label']);
        $this->assertSame('type', $detail['chosen']['by']);
        $this->assertSame('group', $this->body('revenue_by_waiter', ['by' => 'junk'])['chosen']['by']);   // an unknown choice falls back to the default
    }

    public function test_orders_by_payment_and_the_registry_list_each_paid_order(): void
    {
        $a = $this->sale();
        $b = $this->sale(['craft-ale']);
        $r = $this->body('orders_by_payment');
        $this->assertSame(['#'.$a, '#'.$b], array_column($r['tables'][0]['rows'], 'order'));
        $this->assertStringContainsString('Cash', $r['tables'][0]['rows'][0]['paid_with']);
        $reg = $this->body('account_registry');
        $this->assertSame(2, $reg['kpis'][0]['value']);
        $this->assertSame(10.0, $reg['tables'][0]['totals']['total']);
        $this->assertSame('046', $reg['code']);
    }

    // ------------------------------------------------------------ items

    public function test_item_sales_groups_by_item_waiter_and_order_type(): void
    {
        $this->sale(['lemon-cake', 'craft-ale'], 'Kerry');
        $this->sale(['lemon-cake'], 'James');
        $r = $this->body('item_sales');
        $rows = collect($r['tables'][0]['rows'])->keyBy('name');
        $this->assertSame(['qty' => 2, 'value' => 12.0], ['qty' => $rows['Lemon Cake']['qty'], 'value' => $rows['Lemon Cake']['value']]);
        $this->assertSame(4.0, $rows['Craft Ale']['value']);
        $this->assertSame(16.0, $r['tables'][0]['totals']['value']);
        $this->assertSame(75.0, $rows['Lemon Cake']['share']);
        $this->assertSame('hbar', $r['charts'][0]['type']);
        $this->assertSame('023', $r['code']);
        $this->assertSame('043', $this->body('item_sales', ['scope' => 'shift'])['code']);

        $w = $this->body('item_sales', ['by' => 'waiter']);
        $this->assertSame(['Kerry' => 10.0, 'James' => 6.0], collect($w['tables'][0]['rows'])->pluck('value', 'name')->all());
        $this->assertSame('Every item', $w['tables'][1]['title']);                                     // the item detail follows a different grouping
        $c = $this->body('item_sales', ['by' => 'category']);
        $this->assertSame(16.0, $c['tables'][0]['totals']['value']);
        $t = $this->body('item_sales', ['by' => 'type']);
        $this->assertSame(16.0, $t['tables'][0]['totals']['value']);
    }

    public function test_a_deleted_item_with_a_write_off_shows_in_written_off_and_consumption_not_in_sales(): void
    {
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_call($o, 'POST', '/items', ['item_id' => Item::where('sku', 'classic-burger')->firstOrFail()->id])->assertOk();
        $this->h_call($o, 'POST', '/fire')->assertOk();
        $line = OrderItem::where('order_id', $o)->where('is_modifier', false)->firstOrFail()->id;
        $this->h_call($o, 'DELETE', "/items/$line", ['reason_code' => 'spoiled', 'write_off' => ['type' => 'employee', 'staff_id' => $this->staff('James')->id]])->assertOk();
        $this->sale(['lemon-cake']);

        $off = $this->body('written_off');
        $this->assertSame(1, $off['tables'][0]['rows'][0]['lines']);
        $this->assertGreaterThan(0, $off['tables'][0]['totals']['value']);
        $this->assertSame('Classic Burger', $off['tables'][1]['rows'][0]['name']);
        $this->assertSame('Employee: James', $off['tables'][1]['rows'][0]['bearer']);
        $this->assertSame('Kerry', $off['tables'][1]['rows'][0]['by']);
        $this->assertNotContains('Classic Burger', array_column($this->body('item_sales')['tables'][0]['rows'], 'name'));
        $con = collect($this->body('consumption')['tables'][0]['rows'])->keyBy('name');
        $this->assertSame([1, 0], [$con['Classic Burger']['off'], $con['Classic Burger']['sold']]);
        $this->assertSame([1, 0], [$con['Lemon Cake']['sold'], $con['Lemon Cake']['off']]);
        $meals = $this->body('staff_meals');
        $this->assertSame('James', $meals['tables'][0]['rows'][0]['name']);                            // the employee who bears the cost
        $this->assertSame('021', $this->body('consumption')['code']);
    }

    // ------------------------------------------------------------ cash register

    public function test_the_x_report_matches_the_till_summary(): void
    {
        $this->sale(['lemon-cake']);
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('d', true)])->postJson('/api/till/deposit', ['amount' => 50])->assertOk();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('w', true)])->postJson('/api/till/withdrawal', ['amount' => 20, 'reason' => 'change run'])->assertOk();
        $till = $this->signIn('Kerry')->getJson('/api/till')->json('shift');
        $r = $this->body('shift_total', ['scope' => 'shift']);
        $drawer = collect($r['tables'][0]['rows'])->pluck('amount', 'line');
        $this->assertSame((float) $till['expected_cash'], $drawer['Should be in the drawer']);
        $this->assertSame(36.0, $drawer['Should be in the drawer']);                                      // 0 + 6 + 50 - 20
        $this->assertSame(6.0, $drawer['Cash sales']);
        $this->assertSame(50.0, $drawer['Cash put in']);
        $this->assertSame(-20.0, $drawer['Cash taken out']);
        $this->assertSame('048', $r['code']);
        $this->assertSame('text', $r['kpis'][3]['kind']);                                                     // no variance until the shift is closed
        $this->assertSame('—', $r['kpis'][3]['value']);

        $this->finalClose('Kerry', 35, 'gave a tip back')->assertOk();
        $closed = $this->body('shift_total', ['scope' => 'shift', 'shift_id' => TillShift::where('cashier_id', $this->staff('Kerry')->id)->value('id')]);
        $d2 = collect($closed['tables'][0]['rows'])->pluck('amount', 'line');
        $this->assertSame(35.0, $d2['Counted at closing']);
        $this->assertSame(-1.0, $d2['Difference']);
        $this->assertSame('bad', $closed['kpis'][3]['tone']);
    }

    public function test_the_shift_total_for_a_period_lists_shifts_with_their_variance(): void
    {
        $this->sale();
        $this->finalClose('Kerry', 5, 'short')->assertOk();
        $r = $this->body('shift_total', ['scope' => 'today']);
        $shifts = collect($r['tables'])->firstWhere('title', 'Till shifts that started in this period');
        $this->assertNotNull($shifts);
        $row = collect($shifts['rows'])->firstWhere('cashier', 'Kerry');
        $this->assertSame([6.0, 5.0, -1.0], [$row['expected'], $row['counted'], $row['variance']]);
        $this->assertSame(-1.0, $r['kpis'][2]['value']);
    }

    public function test_the_full_shift_report_lists_refunds_voids_and_cash_movements(): void
    {
        $o = $this->sale();
        $p = Payment::where('order_id', $o)->firstOrFail();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => 'r1'])->postJson('/api/refunds', ['payment_id' => $p->id, 'amount' => 1, 'reason' => 'small refund'])->assertStatus(201);
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('d', true)])->postJson('/api/till/deposit', ['amount' => 10])->assertOk();
        $v = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'v', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_call($v, 'POST', '/void', ['reason' => 'guest left'])->assertOk();
        $r = $this->body('full_shift');
        $by = collect($r['tables'])->keyBy('title');
        $this->assertSame('small refund', $by['Refunds']['rows'][0]['reason']);
        $this->assertSame(1.0, $by['Refunds']['rows'][0]['amount']);
        $this->assertSame('#'.$v, $by['Voided orders']['rows'][0]['order']);
        $this->assertSame(10.0, $by['Cash in and out']['rows'][0]['amount']);
        $this->assertSame(1, $r['kpis'][2]['value']);
    }

    public function test_the_cash_roll_lists_fiscal_receipts_for_these_sales(): void
    {
        $o = $this->sale();
        \App\Models\FiscalReceipt::create(['order_id' => $o, 'plugin_id' => 'etims-vscu', 'status' => 'submitted', 'reference' => 'ABC123']);
        \App\Models\FiscalReceipt::create(['order_id' => $o, 'plugin_id' => 'etims-vscu', 'status' => 'pending', 'last_error' => 'timeout']);
        $r = $this->body('cash_roll');
        $this->assertSame([2, 1, 1], [$r['kpis'][0]['value'], $r['kpis'][1]['value'], $r['kpis'][2]['value']]);
        $this->assertSame('ABC123', $r['tables'][0]['rows'][0]['reference']);
        $this->assertSame('warn', $r['kpis'][2]['tone']);
    }

    // ------------------------------------------------------------ staff and control

    public function test_discounts_and_surcharges_are_listed_with_their_effect_and_who_gave_them(): void
    {
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'd', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_call($o, 'POST', '/items', ['item_id' => Item::where('sku', 'lemon-cake')->firstOrFail()->id])->assertOk();
        \App\Models\Discount::create(['order_id' => $o, 'type' => 'percent', 'source' => 'manual', 'value' => 10, 'stackable' => true, 'applied_by_staff_id' => $this->staff('Kerry')->id, 'sign' => -1, 'label' => 'Manager 10%', 'kind' => 'order']);
        $this->h_call($o, 'POST', '/fire')->assertOk();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('p', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => []])->assertStatus(201);
        $r = $this->body('discounts');
        $this->assertSame('Manager 10%', $r['tables'][0]['rows'][0]['label']);
        $this->assertSame('Discount', $r['tables'][0]['rows'][0]['kind']);
        $this->assertSame(-0.6, $r['tables'][0]['rows'][0]['amount']);
        $this->assertSame('Kerry', $r['tables'][0]['rows'][0]['by']);
        $this->assertSame(0.6, $r['kpis'][0]['value']);
        $this->assertSame('warn', $r['kpis'][0]['tone']);
    }

    public function test_sensitive_operations_come_from_the_audit_log_and_the_shift_view_shows_only_my_own(): void
    {
        $v = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'v', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_call($v, 'POST', '/void', ['reason' => 'guest left'])->assertOk();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('n', true)])->postJson('/api/till/no_sale', ['reason' => 'change for a guest'])->assertOk();
        $day = $this->body('sensitive');
        $what = array_column($day['tables'][0]['rows'], 'what');
        $this->assertContains('Order voided', $what);
        $this->assertContains('Drawer opened without a sale', $what);
        $this->assertSame('hbar', $day['charts'][0]['type']);
        $this->assertFalse($day['charts'][0]['money']);
        $this->assertFalse($this->body('sensitive', ['scope' => 'shift'], 'Kerry')['empty']);
    }

    public function test_payments_to_employees_and_attendance_report_their_ledgers(): void
    {
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('w', true)])->postJson('/api/till/deposit', ['amount' => 30])->assertOk();
        $p = $this->body('staff_payments');
        $this->assertSame(30.0, $p['kpis'][0]['value']);
        $this->assertSame(30.0, $p['tables'][0]['rows'][0]['amount']);
        \App\Models\AttendanceSession::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'staff_id' => $this->staff('James')->id, 'clock_in_at' => now()->subHours(3), 'clock_out_at' => now(), 'clock_in_source' => 'pin', 'clock_out_source' => 'pin']);
        $a = $this->body('attendance');
        $this->assertSame('James', $a['tables'][0]['rows'][0]['name']);
        $this->assertSame(3.0, $a['tables'][0]['rows'][0]['hours']);
    }

    // ------------------------------------------------------------ overview and export

    public function test_the_overview_gives_cards_and_charts_for_the_whole_picture(): void
    {
        $this->sale(['lemon-cake', 'craft-ale']);
        $r = $this->body('overview');
        $this->assertFalse($r['empty']);
        $this->assertSame(10.0, $r['kpis'][0]['value']);
        $this->assertSame(1, $r['kpis'][1]['value']);
        $this->assertSame(['trend', 'mix', 'items', 'waiters'], array_column($r['charts'], 'id'));
        $this->assertSame('bar', $r['charts'][0]['type']);                                           // hourly for one day
        $wk = $this->body('overview', ['scope' => 'week']);
        $this->assertSame('line', $wk['charts'][0]['type']);                                          // daily over a week
    }

    public function test_an_empty_period_is_flagged_empty_for_every_report_and_none_of_them_fail(): void
    {
        foreach (array_keys(ReportEngine::catalog()) as $key) {
            $r = $this->body($key, ['scope' => 'yesterday']);
            $this->assertIsArray($r['kpis'], $key);
            $this->assertIsArray($r['tables'], $key);
        }
        $this->assertTrue($this->body('revenue_by_type', ['scope' => 'yesterday'])['empty']);
    }

    public function test_every_report_builds_with_real_data_and_returns_the_common_shape(): void
    {
        $this->sale(['lemon-cake', 'craft-ale']);
        foreach (array_keys(ReportEngine::catalog()) as $key) {
            foreach (['today', 'shift'] as $scope) {
                $r = $this->body($key, ['scope' => $scope]);
                foreach (['key', 'title', 'blurb', 'code', 'scope', 'currency', 'kpis', 'charts', 'tables', 'notes', 'empty', 'options', 'chosen'] as $f) {
                    $this->assertArrayHasKey($f, $r, "$key/$scope is missing $f");
                }
                foreach ($r['tables'] as $t) {
                    foreach ($t['rows'] as $row) {
                        foreach ($t['columns'] as $c) {
                            $this->assertArrayHasKey($c['key'], $row, "$key: column {$c['key']} has no value");
                        }
                    }
                }
                foreach ($r['charts'] as $c) {
                    foreach ($c['series'] as $s) {
                        $this->assertCount(count($c['labels']), $s['data'], "$key chart {$c['id']}: labels and data differ");
                    }
                }
            }
        }
    }

    public function test_the_csv_download_has_every_table_and_neutralises_formulas(): void
    {
        $this->sale(['lemon-cake']);
        $res = $this->signIn('Kerry')->get('/api/reports/run/item_sales?scope=today&format=csv')->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="item-sales-', $res->headers->get('Content-Disposition'));
        $csv = $res->getContent();
        $this->assertStringContainsString('Lemon Cake', $csv);
        $this->assertStringContainsString('Total', $csv);
        $engine = app(ReportEngine::class);
        $out = $engine->csv(['title' => 'T', 'scope' => ['label' => 'x'], 'generated_at' => 'now', 'kpis' => [['label' => '=1+1', 'value' => 1]],
            'tables' => [['title' => '+cmd', 'columns' => [['key' => 'a', 'label' => '@x', 'type' => 'text']], 'rows' => [['a' => '-2+3']], 'totals' => null]]]);
        foreach (["'=1+1", "'+cmd", "'@x", "'-2+3"] as $needle) {
            $this->assertStringContainsString($needle, $out);
        }
        $this->signIn('James')->get('/api/reports/run/item_sales?scope=today&format=csv')->assertStatus(403);
    }
}
