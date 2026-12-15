<?php

namespace Tests;

use App\Support\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The tenant context is resolved once and cached statically;
        // without a flush it would leak across tests in the same process.
        TenantContext::flush();
    }
}
