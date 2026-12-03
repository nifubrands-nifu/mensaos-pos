<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;

/** Phase 8: the terminal's API must not grow an unauthenticated door by accident. */
class SecurityTest extends PosApiTestCase
{
    /** The only API routes that work without a signed-in session. Adding to this list is a security decision. */
    private const PUBLIC = [
        'api/csrf', 'api/webhooks/payments/{plugin}/{token}', 'api/devices/heartbeat', 'api/notices/login',
        'api/auth/login', 'api/auth/logout', 'api/attendance/status', 'api/attendance/clock-in', 'api/attendance/clock-out',
    ];

    /** Areas with their own guard (pairing code, station code, device token or the employee's PIN checked inside the call). */
    private const OWN_GUARD_PREFIXES = ['api/v1/', 'api/install/', 'api/hub/', 'api/station/', 'api/attendance/'];

    private const OWN_GUARD_ROUTES = ['api/theme', 'api/login-image', 'api/auth/login-password', 'api/sync/tick'];

    public function test_every_api_route_needs_a_session_unless_it_is_on_the_public_list(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $r) {
            if (! str_starts_with($r->uri(), 'api/') || in_array($r->uri(), self::PUBLIC, true) || in_array($r->uri(), self::OWN_GUARD_ROUTES, true)) {
                continue;
            }
            foreach (self::OWN_GUARD_PREFIXES as $pre) {
                if (str_starts_with($r->uri(), $pre) && ! in_array('auth', $r->gatherMiddleware(), true)) {
                    continue 2;
                }
            }
            if (! in_array('auth', $r->gatherMiddleware(), true)) {
                $open[] = implode('|', $r->methods()).' '.$r->uri();
            }
        }
        $this->assertSame([], $open, 'API routes without auth: '.implode(', ', $open));
    }

    public function test_signed_out_requests_get_a_json_401_not_a_page(): void
    {
        $this->getJson('/api/audit/events')->assertStatus(401)->assertJsonPath('ok', false);
    }

    public function test_responses_carry_the_security_headers_but_stay_cacheable(): void
    {
        $r = $this->get('/api/csrf');
        $r->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringNotContainsString('no-store', (string) $this->get('/')->headers->get('Cache-Control'));
    }
}
