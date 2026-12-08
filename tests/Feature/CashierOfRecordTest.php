<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\Staff;
use App\Models\TillShift;
use App\Services\Till\TillService;

/** The cashier is whoever settles a shift's first order; only they settle, unless the Back Office allows more or a manager steps in. */
class CashierOfRecordTest extends PosApiTestCase
{
    protected bool $openTills = false;

    private function sent(string $as): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::find($o)->revision])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => Order::find($o)->revision])->assertOk();

        return $o;
    }

    private function pay(int $o, string $as, float $amount)
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson("/api/orders/$o/payments", ['plugin_id' => 'cash', 'amount' => $amount]);
    }

    private function openBy(string $name): TillShift
    {
        $s = $this->staff($name);

        return TillShift::create(['cashier_id' => $s->id, 'status' => 'open', 'opening_float' => 0, 'opened_at' => now(), 'opened_by_id' => $s->id]);
    }

    public function test_the_first_person_to_settle_becomes_the_cashier_and_nobody_else_may_settle(): void
    {
        $shift = $this->openBy('James');
        $this->pay($this->sent('James'), 'James', 6)->assertStatus(201);
        $this->assertSame($this->staff('James')->id, (int) $shift->refresh()->cashier_staff_id);
        $this->pay($this->sent('Eugene'), 'Eugene', 6)->assertStatus(403)->assertJsonPath('code', 'NOT_THE_CASHIER');
    }

    public function test_a_manager_may_settle_without_becoming_the_cashier_and_more_cashiers_can_be_allowed(): void
    {
        $shift = $this->openBy('James');
        $this->pay($this->sent('James'), 'James', 6)->assertStatus(201);
        $this->pay($this->sent('Kerry'), 'Kerry', 6)->assertStatus(201);
        $this->assertSame($this->staff('James')->id, (int) $shift->refresh()->cashier_staff_id);
        Staff::where('name', 'Eugene')->update(['settle_extra' => true]);
        $this->pay($this->sent('Eugene'), 'Eugene', 6)->assertStatus(201);
        $this->assertSame($this->staff('James')->id, (int) $shift->refresh()->cashier_staff_id);
    }

    public function test_clocking_out_releases_the_cashier_and_the_next_to_settle_takes_over(): void
    {
        $shift = $this->openBy('James');
        $this->pay($this->sent('James'), 'James', 6)->assertStatus(201);
        app(TillService::class)->releaseCashier($this->staff('James')->id);
        $this->assertNull($shift->refresh()->cashier_staff_id);
        $this->pay($this->sent('Eugene'), 'Eugene', 6)->assertStatus(201);
        $this->assertSame($this->staff('Eugene')->id, (int) $shift->refresh()->cashier_staff_id);
    }

    public function test_a_bill_can_be_settled_by_several_payments(): void
    {
        $this->openBy('James');
        $o = $this->sent('James');
        $this->assertFalse($this->pay($o, 'James', 2.5)->assertStatus(201)->json('closed'));
        $this->assertTrue($this->pay($o, 'James', 3.5)->assertStatus(201)->json('closed'));
    }
}
