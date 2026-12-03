<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The setup page's progress check. Written but never run where this was built. */
class InstallProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_progress_says_not_activated_before_setup_and_never_errors(): void
    {
        $this->getJson('/api/install/progress')->assertOk()->assertJsonPath('activated', false);
    }

    public function test_setup_needs_the_back_office_first_and_creates_no_user_when_it_is_unreachable(): void
    {
        \Illuminate\Support\Facades\Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->postJson('/api/install/connect', ['cloud_url' => 'https://cloud.test', 'username' => 'Admin', 'password' => 'x'])->assertStatus(502)->assertJsonPath('code', 'CLOUD_UNREACHABLE');
        $this->assertNull(\App\Services\Hub\Install::state());
        $this->assertSame(0, \App\Models\Staff::count(), 'the till never makes a user of its own');
    }

    public function test_setup_signs_in_to_the_back_office_with_the_site_code_and_stores_the_connection(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'cloud.test/api/v1/connect' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'token' => 'tok123', 'terminal' => 'POS-1', 'site' => ['code' => 'MAIN', 'name' => 'Main site']]),
            '*' => \Illuminate\Support\Facades\Http::response(['ok' => false], 500),
        ]);
        $this->postJson('/api/install/connect', ['cloud_url' => 'https://cloud.test', 'username' => 'Admin', 'password' => 'secret', 'site_code' => 'MAIN'])->assertOk()->assertJsonPath('status.site.code', 'MAIN');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v1/connect') && $r['site_code'] === 'MAIN' && $r['username'] === 'Admin');
        $this->assertNotNull(\App\Services\Hub\Install::state());
        $this->assertSame(0, \App\Models\Staff::count(), 'users arrive from the Back Office, not from the till');
    }
}
