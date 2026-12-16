<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\QueueToken;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B3.2 — the queue desk: call / start / no-answer / recall / done
 *  over today's tokens, the visit-side effects through the flow map
 *  (start → serving state, done → next state + next queue's token),
 *  status guards, today's-queue-only guard, and scope negatives. */
class QueueDeskTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        return $user;
    }

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B3.2'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function patient(User $user): Patient
    {
        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    /** A real visit + triage token through the funnel — tokens get
     *  genuine counter numbers, the visit is genuinely open. Context
     *  is set explicitly: per-request ResolveTenantContext does this
     *  for HTTP calls, but the service is invoked directly here. */
    protected function checkedIn(User $user): Visit
    {
        \App\Support\TenantContext::set($user->company_id, $user->branch_id);

        return app(VisitService::class)->checkInWalkIn(
            $this->patient($user), null, 'walk_in', null, $user);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/visits/queue')->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        $this->actingAs($user)->get('/visits/queue')->assertForbidden();
        $this->actingAs($user)->post('/visits/queue/call-next', ['service_point' => 'triage'])->assertForbidden();
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call")->assertForbidden();
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/start")->assertForbidden();
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/no-answer")->assertForbidden();
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/recall")->assertForbidden();
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/done")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B3.2']);
        $this->assertSame('waiting', $token->fresh()->status);
    }

    public function test_call_next_announces_the_first_waiting_token(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $first = $this->checkedIn($user);
        $second = $this->checkedIn($user);

        $this->actingAs($user)->post('/visits/queue/call-next', ['service_point' => 'triage'])
            ->assertRedirect();

        $this->assertSame('called', $first->currentToken('triage')->fresh()->status);
        $this->assertNotNull($first->currentToken('triage')->called_at);
        $this->assertSame('waiting', $second->currentToken('triage')->fresh()->status);
        $this->assertSame('waiting_triage', $first->fresh()->status); // call is queue-only
        $this->assertDatabaseHas('audit_entries', ['page_key' => 'B3.2', 'record_type' => QueueToken::class]);
    }

    public function test_call_next_on_empty_queue_errors(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $this->actingAs($user)->post('/visits/queue/call-next', ['service_point' => 'triage'])
            ->assertSessionHasErrors(['token']);
    }

    public function test_specific_waiting_token_can_be_called(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call")->assertRedirect();

        $this->assertSame('called', $token->fresh()->status);
    }

    public function test_calling_a_non_waiting_token_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');
        app(VisitService::class)->call($token, $user);

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call")
            ->assertSessionHasErrors(['token']);

        $this->assertSame('called', $token->fresh()->status);
    }

    public function test_start_moves_token_to_service_and_visit_to_triage(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call");
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/start")->assertRedirect();

        $token->refresh();
        $this->assertSame('in_service', $token->status);
        $this->assertNotNull($token->started_at);
        $this->assertSame('in_triage', $visit->fresh()->status);
    }

    public function test_start_requires_a_call_first(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/start")
            ->assertSessionHasErrors(['token']);

        $this->assertSame('waiting', $token->fresh()->status);
        $this->assertSame('waiting_triage', $visit->fresh()->status);
    }

    public function test_no_answer_parks_then_recall_reannounces(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call");
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/no-answer")->assertRedirect();
        $this->assertSame('no_answer', $token->fresh()->status);
        $this->assertSame('waiting_triage', $visit->fresh()->status); // still queued

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/recall")->assertRedirect();
        $token->refresh();
        $this->assertSame('called', $token->status);
        $this->assertSame(1, $token->recall_count);
    }

    public function test_no_answer_and_recall_reject_wrong_states(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        // waiting — can't be no-answer'd or recalled
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/no-answer")
            ->assertSessionHasErrors(['token']);
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/recall")
            ->assertSessionHasErrors(['token']);
    }

    public function test_done_sends_visit_to_doctor_queue_with_fresh_token(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call");
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/start");
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/done")->assertRedirect();

        $token->refresh();
        $this->assertSame('done', $token->status);
        $this->assertNotNull($token->done_at);

        $visit->refresh();
        $this->assertSame('waiting_doctor', $visit->status);

        // The consultation queue got its first token.
        $next = $visit->currentToken('consultation');
        $this->assertNotNull($next);
        $this->assertSame('waiting', $next->status);
        $this->assertSame(1, $next->token_number);
        $this->assertSame('C-01', $next->label());
    }

    public function test_done_on_consultation_token_completes_visit_and_mirrors(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $service = app(VisitService::class);

        // Walk triage through: call → start → done → consultation token.
        $triage = $visit->currentToken('triage');
        $service->call($triage, $user);
        $service->start($triage, $user);
        $service->complete($triage, $user);

        $consult = $visit->fresh()->currentToken('consultation');
        $service->call($consult, $user);
        $service->start($consult, $user);
        $this->assertSame('in_consultation', $visit->fresh()->status);
        $service->complete($consult, $user);

        $this->assertSame('done', $consult->fresh()->status);
        $this->assertSame('completed', $visit->fresh()->status);
        $this->assertNull($visit->fresh()->open_key);
        $this->assertSame(2, QueueToken::count()); // no third token
    }

    public function test_done_requires_in_service(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/done")
            ->assertSessionHasErrors(['token']);
    }

    public function test_yesterdays_tokens_cannot_be_operated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $visit->currentToken('triage');
        $token->forceFill(['queue_date' => now()->subDay()->toDateString()])->save();

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call")
            ->assertSessionHasErrors(['token']);

        $this->assertSame('waiting', $token->fresh()->status);
    }

    public function test_call_next_rejects_unknown_service_point(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $this->actingAs($user)->post('/visits/queue/call-next', ['service_point' => 'lab'])
            ->assertSessionHasErrors(['service_point']);
    }

    public function test_cross_branch_tokens_are_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $visit = Visit::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id,
        ]);
        // forceFill — tenant columns aren't in the model's Fillable
        // (the scope traits own them).
        $token = new QueueToken;
        $token->forceFill([
            'visit_id' => $visit->id, 'service_point' => 'triage',
            'token_number' => 1, 'queue_date' => now()->toDateString(),
            'status' => 'waiting', 'company_id' => $otherCompany->id,
            'branch_id' => $otherBranch->id,
        ])->save();

        foreach (['call', 'start', 'no-answer', 'recall', 'done'] as $action) {
            $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/{$action}")->assertNotFound();
        }
    }

    public function test_page_lists_todays_queue_by_point(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $this->checkedIn($user);

        $this->actingAs($user)->get('/visits/queue')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/QueueDesk')
                ->has('waiting', 1)
                ->where('servicePoint', 'triage')
                ->where('stats.waiting', 1));
    }
}
