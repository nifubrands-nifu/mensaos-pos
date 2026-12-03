<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Services\SmartOps\LiveOps;

/** Not executed in the authoring environment: run `php artisan test` before relying on it. */
class SmartOpsTest extends PosApiTestCase
{
    public function test_the_snapshot_describes_tables_and_open_bills(): void
    {
        $snap = LiveOps::snapshot();
        $this->assertArrayHasKey('kpis', $snap);
        $this->assertSame((int) collect($snap['sections'])->sum('total'), $snap['kpis']['tables_total']);
    }

    public function test_only_sensitive_audit_rows_become_owner_events(): void
    {
        $void = AuditLog::create(['event_type' => 'order_voided', 'payload' => ['total' => 12.5], 'reason' => 'Wrong table']);
        $e = LiveOps::sensitiveEvent($void);
        $this->assertSame(['void', 'high', 1250], [$e['kind'], $e['severity'], $e['amount_cents']]);
        $this->assertNull(LiveOps::sensitiveEvent(AuditLog::create(['event_type' => 'order_opened'])));
    }
}
