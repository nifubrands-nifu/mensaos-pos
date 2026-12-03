<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Models\TillShift;
use App\Services\Attendance\AttendanceService;
use Database\Seeders\DemoWorldSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class PosApiTestCase extends TestCase
{
    use RefreshDatabase;

    /** Payments need an open till shift, so by default every employee starts with one (float 0). Tests about shifts switch this off. */
    protected bool $openTills = true;

    /** Off by default: tests start on an empty floor. A test class that wants the 7 demo orders and tabs sets this to true. */
    protected bool $demoOrders = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pos.devices.spooler' => 'cups']);   // tests fake CUPS commands; on a Windows machine the default would be the Windows spooler
        \App\Services\Sync\SyncConfig::forget();   // the package is cached per process; every test starts without one
        config(['pos.demo_orders' => $this->demoOrders]);
        $this->seed(DemoWorldSeeder::class);
        if ($this->openTills) {
            foreach (Staff::all() as $s) {
                TillShift::create(['cashier_id' => $s->id, 'status' => 'open', 'opening_float' => 0, 'opened_at' => now()]);
            }
        }
    }

    /**
     * Signed-in POS request as this employee, tied to their active attendance
     * session exactly as a real PIN sign-in would be (the seeder clocks everyone in).
     */
    /** A tab name nobody else has used in this test (two open tabs may not share one). */
    protected function tabName(): string
    {
        static $n = 0;

        return 't'.(++$n);
    }

    protected function signIn(string|Staff $staff): static
    {
        unset($this->defaultHeaders['Idempotency-Key']);   // withHeaders() is sticky: a key from the last call must not leak into the next request
        $staff = is_string($staff) ? $this->staff($staff) : $staff;
        $session = app(AttendanceService::class)->activeSession($staff->id);

        return $this->actingAs($staff)->withSession(['attendance_session_id' => $session?->id]);
    }

    /** Forget the signed-in employee so the next request is anonymous (actingAs() would otherwise stay in force for the rest of the test). */
    protected function signOut(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this;
    }

    protected function staff(string $name): Staff
    {
        return Staff::where('name', $name)->firstOrFail();
    }

    /** Closes the till the way a cashier with a wrong count must: the same entry until the third makes it final. */
    protected function finalClose(string $as, float $amount, ?string $note = null)
    {
        $r = null;
        for ($i = 0; $i < 3; $i++) {
            $r = $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('c', true)])->postJson('/api/till/close', ['counted_cash' => $amount, 'note' => $note]);
            if ($r->json('shift.closed')) {
                break;
            }
        }

        return $r;
    }
}
