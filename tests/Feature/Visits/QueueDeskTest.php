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

/** B3.2 — the queue desk: an announce-only calling desk at the
 *  reception point. call / no-answer / recall operate today's
 *  reception tokens; the desk call IS the hand-off (mints the
 *  visit's triage token); start / done are refused — service
 *  happens on the point's own lane. Also covers status guards,
 *  today's-queue-only guard, and scope negatives. */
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
        $token = $this->callAtReception($visit, $user);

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

        $this->actingAs($user)->post('/visits/queue/call-next', ['service_point' => 'reception'])
            ->assertRedirect();

        $desk = $first->currentToken('reception')->fresh();
        $this->assertSame('called', $desk->status);
        $this->assertNotNull($desk->called_at);
        // The desk call IS the hand-off — a triage token now waits on the lane.
        $this->assertSame('waiting', $first->currentToken('triage')->status);
        $this->assertSame('waiting', $second->currentToken('reception')->status);
        $this->assertNull($second->currentToken('triage'));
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
        $token = $this->callAtReception($visit, $user);

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call")->assertRedirect();

        $this->assertSame('called', $token->fresh()->status);
    }

    public function test_calling_a_non_waiting_token_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);
        app(VisitService::class)->call($token, $user);

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/call")
            ->assertSessionHasErrors(['token']);

        $this->assertSame('called', $token->fresh()->status);
    }

    public function test_desk_cannot_start_service(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user); // the handed-off triage token

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/start")
            ->assertSessionHasErrors(['token']);

        $this->assertSame('waiting', $token->fresh()->status);
        $this->assertSame('waiting_triage', $visit->fresh()->status);
    }

    public function test_start_requires_a_call_first(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);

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
        $token = $this->callAtReception($visit, $user);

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
        $token = $this->callAtReception($visit, $user);

        // waiting — can't be no-answer'd or recalled
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/no-answer")
            ->assertSessionHasErrors(['token']);
        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/recall")
            ->assertSessionHasErrors(['token']);
    }

    public function test_desk_cannot_complete_service(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user); // the handed-off triage token

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/done")
            ->assertSessionHasErrors(['token']);

        $this->assertSame('waiting', $token->fresh()->status);
        $this->assertSame('waiting_triage', $visit->fresh()->status);
        $this->assertNull($visit->currentToken('consultation'));
    }

    public function test_done_on_consultation_token_completes_visit_and_mirrors(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $service = app(VisitService::class);

        // Walk the lanes: desk call hands to triage; the triage lane
        // serves it and hands to consultation, whose lane completes.
        $triage = $this->callAtReception($visit, $user);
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
        // reception + triage + consultation — no fourth token.
        $this->assertSame(3, QueueToken::count());
    }

    public function test_done_requires_in_service(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);

        $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/done")
            ->assertSessionHasErrors(['token']);
    }

    public function test_yesterdays_tokens_cannot_be_operated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);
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

        // Announce actions still look the token up first — invisible.
        foreach (['call', 'no-answer', 'recall'] as $action) {
            $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/{$action}")->assertNotFound();
        }

        // Service actions are refused at the desk before any lookup.
        foreach (['start', 'done'] as $action) {
            $this->actingAs($user)->post("/visits/queue/tokens/{$token->id}/{$action}")
                ->assertSessionHasErrors(['token']);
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
                ->where('servicePoint', 'reception')
                ->where('stats.waiting', 1));
    }

    public function test_date_range_widens_the_queue_beyond_today(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $old = $this->checkedIn($user);
        $old->currentToken('reception')
            ->forceFill(['queue_date' => now()->subDays(3)->toDateString()])->save();
        $this->checkedIn($user); // today's token

        // Default — today only.
        $this->actingAs($user)->get('/visits/queue')
            ->assertInertia(fn ($page) => $page
                ->component('Visits/QueueDesk')
                ->has('waiting', 1));

        // A picked window covers both tokens — point + range travel.
        $this->actingAs($user)->get('/visits/queue?point=reception'
            .'&from='.now()->subDays(3)->toDateString()
            .'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 2)
                ->where('filters.from', now()->subDays(3)->toDateString())
                ->where('filters.to', now()->toDateString()));
    }
}
