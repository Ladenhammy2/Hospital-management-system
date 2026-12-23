<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Encounter;
use App\Models\NursingNote;
use App\Models\NursingTask;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.1 — the doctor's worklist: consultation-point tokens in
 *  clinical order, the mine/unassigned scope, and the one-move
 *  Start (call → in_service → in_consultation + encounter open —
 *  D-2). Plus the B5.2 chart shell read. */
class DoctorWorklistTest extends TestCase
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

    /** One role carrying every grant the test needs — 'B5.1' => caps,
     *  'B5.2' => caps, … — attached as the user's primary role. */
    protected function grant(User $user, array $grants): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach ($grants as $pageKey => $caps) {
            RolePermission::create(array_merge(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    /** Push a walk-in all the way through triage → returns the visit
     *  sitting waiting_doctor with a live consultation token. */
    protected function consultationReady(User $user, ?int $doctorProfileId = null): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'test complaint', $user);

        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user, $doctorProfileId);

        return $visit->fresh();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/consultations')->assertRedirect('/login');
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consultationReady($user);
        $token = $visit->currentToken('consultation');

        $this->actingAs($user)->get('/consultations')->assertForbidden();
        $this->actingAs($user)->post("/consultations/tokens/{$token->id}/start")->assertForbidden();
        $this->actingAs($user)->get("/visits/{$visit->id}/consult")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.1']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.2']);
    }

    public function test_worklist_lists_consultation_tokens_in_clinical_order(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view']]);

        $first = $this->consultationReady($user);   // unassessed — sorts last
        $second = $this->consultationReady($user);  // urgent — jumps ahead
        $second->update(['priority' => 'urgent']);

        $this->actingAs($user)->get('/consultations?scope=all')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Worklist')
                ->has('waiting', 2)
                ->where('waiting.0.visit_number', $second->visit_number)
                ->where('waiting.0.priority', 'urgent')
                ->where('waiting.1.visit_number', $first->visit_number)
                ->where('stats.waiting', 2));
    }

    public function test_date_range_widens_the_lane_beyond_today(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view']]);

        $old = $this->consultationReady($user);
        $old->currentToken('consultation')
            ->forceFill(['queue_date' => now()->subDays(3)->toDateString()])->save();
        $this->consultationReady($user); // today's token

        // Default — today only.
        $this->actingAs($user)->get('/consultations')
            ->assertInertia(fn ($page) => $page->has('waiting', 1));

        // A picked window covers both — and an inverted range swaps.
        $this->actingAs($user)->get('/consultations?scope=all'
            .'&from='.now()->subDays(3)->toDateString()
            .'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 2)
                ->where('filters.from', now()->subDays(3)->toDateString())
                ->where('filters.to', now()->toDateString()));

        $this->actingAs($user)->get('/consultations?scope=all'
            .'&from='.now()->toDateString()
            .'&to='.now()->subDays(3)->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 2)
                ->where('filters.from', now()->subDays(3)->toDateString()));
    }

    public function test_mine_scope_shows_unassigned_plus_my_visits_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        // Actor's own staff→doctor link: staff.user_id → doctor_profiles.staff_id.
        $staff = \App\Models\Staff::factory()->create([
            'user_id' => $user->id, 'company_id' => $user->company_id,
        ]);
        $myProfile = \App\Models\DoctorProfile::factory()->create([
            'staff_id' => $staff->id, 'company_id' => $user->company_id,
        ]);
        $otherProfile = \App\Models\DoctorProfile::factory()->create([
            'company_id' => $user->company_id,
        ]);

        $mine = $this->consultationReady($user, $myProfile->id);
        $pool = $this->consultationReady($user);                     // unassigned
        $other = $this->consultationReady($user, $otherProfile->id); // another doctor's

        $this->actingAs($user)->get('/consultations?scope=mine')
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 2));

        $this->actingAs($user)->get('/consultations?scope=all')
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 3));
    }

    public function test_start_opens_consultation_and_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view', 'edit']]);
        $visit = $this->consultationReady($user);
        $token = $visit->currentToken('consultation');

        $this->actingAs($user)->post("/consultations/tokens/{$token->id}/start")
            ->assertRedirect(route('visits.consult', $visit->id, false));

        $this->assertSame('in_service', $token->fresh()->status);
        $this->assertSame('in_consultation', $visit->fresh()->status);

        $e = Encounter::sole();
        $this->assertSame($visit->id, $e->visit_id);
        $this->assertSame('outpatient', $e->encounter_type);
        $this->assertSame($user->id, $e->started_by);
        $this->assertNotNull($e->started_at);
        $this->assertTrue($e->isOpen());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.1',
            'record_type' => Encounter::class,
        ]);
    }

    public function test_start_is_idempotent_on_open_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view', 'edit']]);
        $visit = $this->consultationReady($user);
        $token = $visit->currentToken('consultation');

        $this->actingAs($user)->post("/consultations/tokens/{$token->id}/start");
        $encounter = Encounter::sole();

        // Second press on the in-service token — same encounter back,
        // no new row, no error.
        $this->actingAs($user)->post("/consultations/tokens/{$token->id}/start")
            ->assertRedirect();

        $this->assertSame(1, Encounter::count());
        $this->assertSame($encounter->id, $visit->fresh()->currentEncounter()->id);
    }

    public function test_non_consultation_token_cannot_start(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $visit = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);

        $triageToken = $this->callAtReception($visit, $user);

        // Wrong point entirely — 404 (not this lane's token).
        $this->actingAs($user)->post("/consultations/tokens/{$triageToken->id}/start")
            ->assertNotFound();
    }

    public function test_cross_branch_token_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view', 'edit']]);

        $other = $this->makeUser();
        $visit = $this->consultationReady($other);
        $token = $visit->currentToken('consultation');

        $this->actingAs($user)->post("/consultations/tokens/{$token->id}/start")
            ->assertNotFound();
        $this->assertSame('waiting',
            \App\Models\QueueToken::withoutGlobalScopes()->find($token->id)->status);
    }

    public function test_chart_shell_renders_context_rail(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view']]);
        $visit = $this->consultationReady($user);
        TenantContext::set($user->company_id, $user->branch_id);

        NursingNote::factory()->create([
            'visit_id' => $visit->id, 'note' => 'guarding the abdomen',
        ]);
        NursingTask::factory()->create([
            'visit_id' => $visit->id, 'task' => 'recheck BP',
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Consult')
                ->where('visit.visit_number', $visit->visit_number)
                ->where('visit.complaint', 'test complaint')
                ->has('context.notes', 1)
                ->where('context.notes.0.note', 'guarding the abdomen')
                ->has('context.tasks', 1));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B5.2',
        ]);
    }

    public function test_chart_shows_open_encounter_after_start(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view', 'edit'], 'B5.2' => ['view']]);
        $visit = $this->consultationReady($user);
        $token = $visit->currentToken('consultation');

        $this->actingAs($user)->post("/consultations/tokens/{$token->id}/start");

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.type', 'outpatient')
                ->where('encounter.open', true)
                ->where('encounter.started_by', $user->name));
    }
}
