<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\TillShift;

/** The demo history goes through the real services, so the reports read it like real trading. */
class DemoHistoryTest extends PosApiTestCase
{
    protected bool $openTills = false;   // the demo history opens and closes its own shifts

    public function test_demo_history_makes_back_dated_paid_orders_and_closed_shifts(): void
    {
        $this->artisan('demo:history', ['--days' => 3])->assertSuccessful();
        $this->assertGreaterThan(0, Order::where('status', 'closed')->count());
        $this->assertTrue(Order::where('status', 'closed')->where('closed_at', '<', now()->subHours(6))->exists(), 'sales are back-dated');
        $this->assertGreaterThan(0, TillShift::where('status', 'closed')->count());
        $r = $this->signIn('Kerry')->getJson('/api/reports/run/overview?scope=week')->assertOk()->json('report');
        $this->assertFalse($r['empty'] ?? false);
    }

    public function test_it_will_not_pile_onto_real_sales_without_force(): void
    {
        $this->artisan('demo:history', ['--days' => 3])->assertSuccessful();
        $this->artisan('demo:history', ['--days' => 3])->assertFailed();
        $this->artisan('demo:history', ['--days' => 3, '--force' => true])->assertSuccessful();
    }
}
