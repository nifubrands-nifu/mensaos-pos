<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /** Http::fake() called a second time keeps the first stubs (the first match wins), so a test that changes the answer starts from a fresh client. */
    protected function fakeHttp(array|callable|null $stubs = null): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake($stubs);
    }
}
