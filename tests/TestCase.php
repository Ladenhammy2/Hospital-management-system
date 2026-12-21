<?php

namespace Tests;

use App\Models\QueueToken;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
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

    /** Walk a checked-in visit through the reception desk: the desk
     *  call mints the visit's triage token (B3.2 two-stage queue).
     *  Idempotent — returns the existing live triage token when the
     *  visit was already handed over. */
    protected function callAtReception(Visit $visit, User $user): QueueToken
    {
        if ($live = $visit->fresh()->currentToken('triage')) {
            return $live;
        }

        app(VisitService::class)->call($visit->currentToken('reception'), $user);

        return $visit->fresh()->currentToken('triage');
    }
}
