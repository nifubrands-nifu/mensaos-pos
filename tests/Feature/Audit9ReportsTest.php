<?php

namespace Tests\Feature;

/** Audit area 9: report parameters are validated, not trusted. */
class Audit9ReportsTest extends PosApiTestCase
{
    public function test_an_unknown_scope_is_refused(): void
    {
        $this->expectException(\App\Exceptions\ApiException::class);
        \App\Services\Reports\ReportContext::make($this->staff('Kerry'), ['scope' => 'forever']);
    }

    public function test_a_reversed_range_is_refused(): void
    {
        $this->expectException(\App\Exceptions\ApiException::class);
        \App\Services\Reports\ReportContext::make($this->staff('Kerry'), ['scope' => 'range', 'from' => '2026-10-10', 'to' => '2026-10-01']);
    }
}
