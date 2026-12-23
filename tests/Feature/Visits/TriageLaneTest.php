<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\QueueToken;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Specialty;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B3.4 — the triage lane: nurse-facing queue surface fixed to the
 *  triage point. Token ops carry the B3.4 audit key, send-to-doctor
 *  routes the visit (doctor + note → waiting_doctor + consultation
 *  token), patient-left cancels, and non-triage tokens 404 here. */
class TriageLaneTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B3.4'): Role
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

    protected function doctor(User $user): DoctorProfile
    {
        $desig = Designation::factory()->create([
            'company_id' => $user->company_id, 'is_clinical' => true,
        ]);
        $staff = Staff::factory()->create([
            'company_id' => $user->company_id, 'designation_id' => $desig->id,
        ]);

        return DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'specialty_id' => Specialty::factory()->create(['company_id' => $user->company_id])->id,
            'clinic_id' => Clinic::factory()->create([
                'company_id' => $user->company_id,
                'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
            ])->id,
        ]);
    }

    /** Real visit + triage token through the funnel; explicit tenant
     *  context mirrors per-request ResolveTenantContext. */
    protected function checkedIn(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return app(VisitService::class)->checkInWalkIn(
            $this->patient($user), null, 'walk_in', null, $user);
    }

    /** Walk a triage token to in_service via the real ops. */
    protected function inService(User $user, Visit $visit): QueueToken
    {
        $service = app(VisitService::class);
        $token = $this->callAtReception($visit, $user);
        $service->call($token, $user);
        $service->start($token, $user);

        return $token->fresh();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/visits/triage')->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);

        $this->actingAs($user)->get('/visits/triage')->assertForbidden();
        $this->actingAs($user)->post('/visits/triage/call-next')->assertForbidden();
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/call")->assertForbidden();
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/start")->assertForbidden();
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/no-answer")->assertForbidden();
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/recall")->assertForbidden();
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/back-to-waiting")->assertForbidden();
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/send-to-doctor")->assertForbidden();
        $this->actingAs($user)->patch("/visits/triage/tokens/{$token->id}/left", ['reason' => 'x'])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B3.4']);
        $this->assertSame('waiting', $token->fresh()->status);
    }

    public function test_page_shows_the_lane(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $this->callAtReception($this->checkedIn($user), $user); // desk call → triage lane

        $this->actingAs($user)->get('/visits/triage')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Triage')
                ->has('waiting', 1)
                ->has('doctorOptions')
                ->where('stats.waiting', 1));
    }

    public function test_call_next_picks_first_waiting(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $first = $this->callAtReception($this->checkedIn($user), $user);
        $second = $this->callAtReception($this->checkedIn($user), $user);

        $this->actingAs($user)->post('/visits/triage/call-next')->assertRedirect();

        $this->assertSame('called', $first->fresh()->status);
        $this->assertSame('waiting', $second->fresh()->status);
        $this->assertDatabaseHas('audit_entries', ['page_key' => 'B3.4', 'record_type' => QueueToken::class]);
    }

    public function test_start_puts_patient_with_the_nurse(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);

        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/call");
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/start")->assertRedirect();

        $this->assertSame('in_service', $token->fresh()->status);
        $this->assertSame('in_triage', $visit->fresh()->status);
    }

    public function test_send_to_doctor_routes_visit_and_issues_consult_token(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $doctor = $this->doctor($user);
        $visit = $this->checkedIn($user);
        $token = $this->inService($user, $visit);

        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/send-to-doctor", [
            'doctor_profile_id' => $doctor->id,
            'triage_notes' => 'chest pain — urgent',
        ])->assertRedirect();

        $token->refresh();
        $this->assertSame('done', $token->status);

        $visit->refresh();
        $this->assertSame('waiting_doctor', $visit->status);
        $this->assertSame($doctor->id, $visit->doctor_profile_id);
        $this->assertSame('chest pain — urgent', $visit->triage_notes);

        $next = $visit->currentToken('consultation');
        $this->assertSame('C-01', $next->label());
        $this->assertSame('waiting', $next->status);

        // The routing decision is audited under B3.4.
        $this->assertDatabaseHas('audit_entries', [
            'page_key' => 'B3.4', 'record_type' => Visit::class,
        ]);
    }

    public function test_send_to_doctor_without_doctor_keeps_pool(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->inService($user, $visit);

        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/send-to-doctor", [])
            ->assertRedirect();

        $visit->refresh();
        $this->assertSame('waiting_doctor', $visit->status);
        $this->assertNull($visit->doctor_profile_id);
        $this->assertNotNull($visit->currentToken('consultation'));
    }

    public function test_send_requires_in_service(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);

        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/send-to-doctor", [])
            ->assertSessionHasErrors(['token']);
    }

    public function test_send_rejects_cross_company_doctor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->inService($user, $visit);

        $other = DoctorProfile::factory()->create(['company_id' => Company::factory()->create()->id]);

        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/send-to-doctor", [
            'doctor_profile_id' => $other->id,
        ])->assertSessionHasErrors(['doctor_profile_id']);
    }

    public function test_back_to_waiting_requeues_called_token(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);

        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/call");
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/back-to-waiting")
            ->assertRedirect();

        $this->assertSame('waiting', $token->fresh()->status);
        $this->assertSame('waiting_triage', $visit->fresh()->status);
    }

    public function test_patient_left_cancels_visit_and_closes_token(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);
        $visit = $this->checkedIn($user);
        $token = $this->inService($user, $visit);

        $this->actingAs($user)->patch("/visits/triage/tokens/{$token->id}/left", [
            'reason' => 'Left without being seen',
        ])->assertRedirect();

        $visit->refresh();
        $this->assertSame('cancelled', $visit->status);
        $this->assertNull($visit->open_key);
        $this->assertSame('Left without being seen', $visit->cancellation_reason);
        $this->assertSame('skipped', $token->fresh()->status);
    }

    public function test_left_requires_reason(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        $visit = $this->checkedIn($user);
        $token = $this->callAtReception($visit, $user);

        $this->actingAs($user)->patch("/visits/triage/tokens/{$token->id}/left", [])
            ->assertSessionHasErrors(['reason']);
    }

    public function test_non_triage_tokens_are_invisible_on_the_lane(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);
        $visit = $this->checkedIn($user);
        $token = $this->inService($user, $visit);

        // Route to consultation — that token belongs to another lane.
        app(VisitService::class)->complete($token, $user);
        $consult = $visit->fresh()->currentToken('consultation');

        foreach (['call', 'start', 'no-answer', 'recall', 'back-to-waiting', 'send-to-doctor'] as $action) {
            $this->actingAs($user)->post("/visits/triage/tokens/{$consult->id}/{$action}")->assertNotFound();
        }
        $this->actingAs($user)->patch("/visits/triage/tokens/{$consult->id}/left", ['reason' => 'x'])
            ->assertNotFound();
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
        $token = new QueueToken;
        $token->forceFill([
            'visit_id' => $visit->id, 'service_point' => 'triage',
            'token_number' => 1, 'queue_date' => now()->toDateString(),
            'status' => 'waiting', 'company_id' => $otherCompany->id,
            'branch_id' => $otherBranch->id,
        ])->save();

        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/call")->assertNotFound();
        $this->actingAs($user)->post("/visits/triage/tokens/{$token->id}/send-to-doctor", [])->assertNotFound();
    }

    public function test_date_range_widens_the_lane_beyond_today(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $old = $this->callAtReception($this->checkedIn($user), $user); // triage token
        $old->forceFill(['queue_date' => now()->subDays(3)->toDateString()])->save();
        $this->callAtReception($this->checkedIn($user), $user); // today's token

        // Default — today only.
        $this->actingAs($user)->get('/visits/triage')
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Triage')
                ->has('waiting', 1));

        $this->actingAs($user)->get('/visits/triage'
            .'?from='.now()->subDays(3)->toDateString()
            .'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 2)
                ->where('filters.from', now()->subDays(3)->toDateString())
                ->where('filters.to', now()->toDateString()));
    }
}
