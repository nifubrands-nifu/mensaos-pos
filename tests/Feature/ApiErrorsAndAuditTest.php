<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\Route;

class ApiErrorsAndAuditTest extends PosApiTestCase
{
    public function test_unknown_api_route_is_json_404_with_code_and_request_id(): void
    {
        $r = $this->getJson('/api/nope')->assertStatus(404)
            ->assertJsonPath('ok', false)->assertJsonPath('code', 'NOT_FOUND');
        $this->assertNotEmpty($r->headers->get('X-Request-Id'));
        $this->assertSame($r->headers->get('X-Request-Id'), $r->json('request_id'));
    }

    public function test_wrong_method_is_json_405(): void
    {
        $this->getJson('/api/auth/logout')->assertStatus(405)->assertJsonPath('code', 'METHOD_NOT_ALLOWED');
    }

    public function test_valid_client_request_id_is_honoured_and_bad_one_replaced(): void
    {
        $this->getJson('/api/nope', ['X-Request-Id' => 'abcd-1234-efgh'])->assertHeader('X-Request-Id', 'abcd-1234-efgh');
        $bad = $this->getJson('/api/nope', ['X-Request-Id' => 'x y'])->headers->get('X-Request-Id');
        $this->assertNotSame('x y', $bad);
    }

    public function test_server_errors_do_not_leak_details_when_debug_is_off(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/api/_boom', fn () => throw new \RuntimeException('secret-table-name'));

        $r = $this->getJson('/api/_boom')->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR');
        $this->assertStringNotContainsString('secret-table-name', $r->getContent());
        $this->assertStringNotContainsString('RuntimeException', $r->getContent());
    }

    public function test_permission_denied_is_audited_with_request_id_and_ip(): void
    {
        $james = $this->staff('James');
        $this->signIn($james)->getJson('/api/audit/events', ['X-Request-Id' => 'req-denied-0001'])->assertStatus(403);

        $row = AuditLog::where('event_type', AuditEvents::PERMISSION_DENIED)->latest('id')->firstOrFail();
        $this->assertSame($james->id, $row->actor_staff_id);
        $this->assertSame('req-denied-0001', $row->request_id);
        $this->assertNotEmpty($row->ip_address);
        $this->assertSame('AUDIT_VIEW', $row->payload['permission']);
    }

    public function test_manager_reads_and_filters_audit_events(): void
    {
        AuditLogger::log('probe_a', null, ['x' => 1], null, null, ['entity_type' => 'thing', 'entity_id' => 7, 'reason' => 'because', 'before' => ['a' => 1], 'after' => ['a' => 2]]);
        AuditLogger::log('probe_b', null);

        $r = $this->signIn('Kerry')->getJson('/api/audit/events?event_type=probe_a')->assertOk();
        $this->assertSame(1, $r->json('meta.total'));
        $e = $r->json('events.0');
        $this->assertSame('thing', $e['entity_type']);
        $this->assertSame(7, $e['entity_id']);
        $this->assertSame('because', $e['reason']);
        $this->assertSame(['a' => 2], $e['after']);
    }

    public function test_audit_per_page_is_capped_at_100(): void
    {
        $r = $this->signIn('Kerry')->getJson('/api/audit/events?per_page=5000')->assertOk();
        $this->assertSame(100, $r->json('meta.per_page'));
    }
}
