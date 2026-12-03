<?php

namespace Tests\Feature;


/** Phase 10m: staff-to-pay, complimentary and other house accounts. */
class HouseAccountsTest extends PosApiTestCase
{
    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    public function test_accounts_are_created_and_a_staff_account_is_unique_per_employee(): void
    {
        $james = $this->staff('James')->id;
        $this->h_call('POST', '/api/house-accounts', ['kind' => 'staff', 'staff_id' => $james])->assertStatus(201)->assertJsonPath('account.name', 'James');
        $this->h_call('POST', '/api/house-accounts', ['kind' => 'staff', 'staff_id' => $james])->assertStatus(409)->assertJsonPath('code', 'ACCOUNT_EXISTS');
        $this->h_call('POST', '/api/house-accounts', ['kind' => 'complimentary', 'name' => 'Management'])->assertStatus(201);
        $this->h_call('POST', '/api/house-accounts', ['kind' => 'complimentary'])->assertStatus(422);
        $this->h_call('GET', '/api/house-accounts')->assertOk()->assertJsonCount(2, 'accounts');
    }

    public function test_one_call_creates_staff_accounts_for_everyone_without_one(): void
    {
        $n = $this->h_call('POST', '/api/house-accounts/staff')->assertStatus(201)->json('created');
        $this->assertSame(\App\Models\Staff::count(), $n);
        $this->h_call('POST', '/api/house-accounts/staff')->assertStatus(201)->assertJsonPath('created', 0);
    }

    public function test_setting_up_accounts_needs_the_right_or_a_pin(): void
    {
        $this->h_call('POST', '/api/house-accounts', ['kind' => 'other', 'name' => 'Wastage'], 'James')->assertStatus(403)->assertJsonPath('authorization_required', true);
        $this->h_call('POST', '/api/house-accounts', ['kind' => 'other', 'name' => 'Wastage', 'authorizer_pin' => '1234'], 'James')->assertStatus(201);
    }

    public function test_complimentary_accounts_are_not_repaid_and_repayments_cannot_exceed_the_debt(): void
    {
        $c = $this->h_call('POST', '/api/house-accounts', ['kind' => 'complimentary', 'name' => 'Owner'])->json('account.id');
        $this->h_call('POST', "/api/house-accounts/$c/repayments", ['amount' => 1, 'method' => 'payroll'])->assertStatus(422)->assertJsonPath('code', 'NOT_REPAYABLE');
        $s = $this->h_call('POST', '/api/house-accounts', ['kind' => 'staff', 'staff_id' => $this->staff('James')->id])->json('account.id');
        $this->h_call('POST', "/api/house-accounts/$s/repayments", ['amount' => 5, 'method' => 'payroll'])->assertStatus(422)->assertJsonPath('code', 'AMOUNT_EXCEEDS_BALANCE');
    }

    public function test_the_pages_are_served(): void
    {
        $this->get('/house-accounts')->assertOk()->assertSee('house-accounts.js', false);
        $this->get('/till')->assertOk()->assertSee('shift-open.js', false);
    }
}
