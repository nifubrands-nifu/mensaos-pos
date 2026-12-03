<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\Demo\DemoExtras;
use Illuminate\Support\Facades\DB;

class DemoExtrasTest extends PosApiTestCase
{
    public function test_the_extras_load_guests_storage_and_attendance_and_do_not_double_up(): void
    {
        $r = app(DemoExtras::class)->run();
        $this->assertGreaterThan(0, $r['guests']);
        $this->assertTrue(Customer::where('delivery_high_risk', true)->exists());
        $this->assertGreaterThan(0, $r['shelf_batches']);
        $this->assertSame($r['shelf_batches'], DB::table('shelf_batches')->count());
        $this->assertGreaterThan(0, $r['schedules']);

        $again = app(DemoExtras::class)->run();
        $this->assertSame(0, $again['guests']);
        $this->assertSame(0, $again['shelf_batches']);
        $this->assertSame(0, $again['schedules']);
    }
}
