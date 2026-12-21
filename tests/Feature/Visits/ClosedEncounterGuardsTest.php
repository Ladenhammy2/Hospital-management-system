<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\FollowUpService;
use App\Services\MedicalCertificateService;
use App\Services\ReferralService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Audit item 4 (K-4) — the closed-encounter freeze lives in the
 *  services themselves, so no caller path can write an artifact on
 *  a finished chart. These hit the services directly; the HTTP
 *  layer's freeze is covered in each slice's own suite. */
class ClosedEncounterGuardsTest extends TestCase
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

    protected function consulting(User $user): Visit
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
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        return $visit->fresh();
    }

    protected function closedEncounter(User $user): Encounter
    {
        $visit = $this->consulting($user);
        app(ConsultationService::class)->endConsultation($visit, $user);

        return $visit->fresh()->encounters()->latest('id')->first();
    }

    public function test_follow_up_recommend_refuses_a_closed_encounter(): void
    {
        $user = $this->makeUser();
        $encounter = $this->closedEncounter($user);

        $this->expectException(ValidationException::class);
        app(FollowUpService::class)->recommend($encounter, $user, [
            'review_date' => now()->addWeek()->toDateString(),
            'reason' => 'post-close check',
        ]);
    }

    public function test_certificate_issue_refuses_a_closed_encounter(): void
    {
        $user = $this->makeUser();
        $encounter = $this->closedEncounter($user);

        $this->expectException(ValidationException::class);
        app(MedicalCertificateService::class)->issue($encounter, $user, [
            'cert_type' => 'sick_leave', 'title' => 'x', 'body' => 'y',
        ]);
    }

    public function test_referral_create_refuses_an_encounter_on_a_closed_chart(): void
    {
        $user = $this->makeUser();
        $encounter = $this->closedEncounter($user);

        $this->expectException(ValidationException::class);
        app(ReferralService::class)->create($user, [
            'direction' => 'out',
            'patient_id' => $encounter->visit->patient_id,
            'visit_id' => $encounter->visit_id,
            'encounter_id' => $encounter->id,
            'reason' => 'late letter',
        ]);
    }

    public function test_referral_send_refuses_once_the_encounter_is_closed(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        $encounter = $visit->currentEncounter();

        // Draft while open, close the chart, then try to send.
        $referral = app(ReferralService::class)->create($user, [
            'direction' => 'out',
            'patient_id' => $visit->patient_id,
            'visit_id' => $visit->id,
            'encounter_id' => $encounter->id,
            'facility_name' => 'County Hospital',
            'reason' => 'specialist review',
        ], 'B5.10', 'consultations');

        app(ConsultationService::class)->endConsultation($visit->fresh(), $user);

        $this->expectException(ValidationException::class);
        app(ReferralService::class)->transition(
            $referral->fresh(), 'sent', $user, null, 'B5.10', 'consultations');
    }

    public function test_registry_referral_without_encounter_still_creates(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        // B3.6's registry path — no encounter — must not be blocked
        // by the encounter freeze.
        $referral = app(ReferralService::class)->create($user, [
            'direction' => 'out',
            'patient_id' => $patient->id,
            'facility_name' => 'County Hospital',
            'reason' => 'registry referral',
        ]);

        $this->assertEquals('draft', $referral->status);
    }
}
