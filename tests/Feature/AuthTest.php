<?php

namespace Tests\Feature;

class AuthTest extends PosApiTestCase
{
    public function test_valid_pin_signs_in_and_me_returns_staff(): void
    {
        $this->postJson('/api/auth/login', ['pin' => '1234'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('staff.name', 'Kerry')
            ->assertJsonPath('staff.role', 'manager');

        $this->assertAuthenticatedAs($this->staff('Kerry'));
        $this->assertNotNull($this->staff('Kerry')->last_login_at);

        $this->signIn('Kerry')->getJson('/api/auth/me')
            ->assertOk()->assertJsonPath('staff.name', 'Kerry');
    }

    public function test_wrong_pin_is_rejected(): void
    {
        $this->postJson('/api/auth/login', ['pin' => '9999'])
            ->assertStatus(401)
            ->assertJson(['ok' => false, 'error' => 'Incorrect PIN.']);
    }

    public function test_non_numeric_pin_is_a_bad_request(): void
    {
        $this->postJson('/api/auth/login', ['pin' => 'abcd'])->assertStatus(400);
        $this->postJson('/api/auth/login', [])->assertStatus(400);
    }

    public function test_locked_session_is_refused_even_with_the_right_pin(): void
    {
        $this->withSession(['login_locked_until' => time() + 30])
            ->postJson('/api/auth/login', ['pin' => '1234'])
            ->assertStatus(429);
        $this->assertGuest();
    }

    public function test_fifth_wrong_attempt_starts_the_lockout(): void
    {
        $this->withSession(['login_attempts' => 4])
            ->postJson('/api/auth/login', ['pin' => '0000'])
            ->assertStatus(401);

        $this->assertTrue(session('login_locked_until') > time());
    }

    public function test_me_requires_authentication_and_returns_json(): void
    {
        $this->getJson('/api/auth/me')
            ->assertStatus(401)
            ->assertJson(['ok' => false, 'error' => 'Not authenticated.']);

        // Same JSON contract without an Accept header (what plain fetch() sends).
        $this->get('/api/auth/me')->assertStatus(401)->assertJson(['ok' => false]);
    }

    public function test_logout_ends_the_session(): void
    {
        $this->postJson('/api/auth/login', ['pin' => '2345'])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk()->assertJson(['ok' => true]);
        $this->assertGuest();
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_inactive_staff_cannot_sign_in(): void
    {
        $this->staff('Lily')->update(['is_active' => false]);
        $this->postJson('/api/auth/login', ['pin' => '4567'])->assertStatus(401);
    }

    public function test_permissions_me_lists_role_views(): void
    {
        $this->signIn('James')->getJson('/api/permissions/me')
            ->assertOk()
            ->assertJsonPath('role', 'server')
            ->assertJsonPath('views', ['tabs', 'floor_plan', 'all_tables']);
    }
}
