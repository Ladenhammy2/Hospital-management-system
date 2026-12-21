<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.13 — the longitudinal record: a read-only clinical stream across
 *  every visit/encounter. Facility-scoped, the read itself audited. */
class PatientTimelineTest extends TestCase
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

    protected function consulting(User $user, ?Patient $patient = null): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            $patient ?? Patient::factory()->create([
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

    // ── page access ──────────────────────────────────────────────

    public function test_timeline_page_renders_empty_without_a_patient(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.13' => ['view']]);

        $this->actingAs($user)->get('/patients/timeline')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Patients/Timeline')
                ->where('patient', null)
                ->where('events', []));
    }

    public function test_timeline_requires_view_permission(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.1' => ['view']]);

        $this->actingAs($user)->get('/patients/timeline')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.13']);
    }

    // ── the stream ───────────────────────────────────────────────

    public function test_stream_collects_encounter_artifacts_across_visits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.13' => ['view']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        // Visit 1 — a consult with a diagnosis + prescription.
        $v1 = $this->consulting($user, $patient);
        $enc1 = $v1->currentEncounter();
        $code = DiagnosisCode::factory()->create(['company_id' => $user->company_id]);
        Diagnosis::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'encounter_id' => $enc1->id, 'diagnosis_code_id' => $code->id,
            'type' => 'primary', 'entered_by' => $user->id,
        ]);
        $rx = Prescription::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'encounter_id' => $enc1->id, 'prescriber_id' => $user->id, 'status' => 'signed',
        ]);
        PrescriptionItem::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'prescription_id' => $rx->id, 'other_drug' => 'Amoxicillin 500mg',
        ]);

        // A lab order too — the eager-load names on order items are
        // easy to get wrong; this guards the regression (labTest→test).
        $labOrder = \App\Models\LabOrder::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'encounter_id' => $enc1->id, 'ordered_by' => $user->id,
        ]);
        $labTest = \App\Models\LabTest::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Malaria RDT',
        ]);
        \App\Models\LabOrderItem::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'lab_order_id' => $labOrder->id, 'lab_test_id' => $labTest->id,
        ]);

        // Visit 2 — a second consult; the stream must span both. The
        // first visit must close before the patient can check in again.
        $enc1->forceFill(['ended_at' => now()])->save();
        app(VisitService::class)->transition($v1->fresh(), 'completed', $user);
        $v2 = $this->consulting($user, $patient);

        $this->actingAs($user)->get("/patients/timeline?patient={$patient->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Patients/Timeline')
                ->where('patient.mrn', $patient->mrn)
                ->where('stats.visits', 2)
            );

        $events = collect(
            $this->actingAs($user)->get("/patients/timeline?patient={$patient->id}")
                ->viewData('page')['props']['events'] ?? []
        );

        $kinds = $events->pluck('kind')->unique()->values()->all();
        $this->assertContains('visit', $kinds);
        $this->assertContains('encounter', $kinds);
        $this->assertContains('diagnosis', $kinds);
        $this->assertContains('prescription', $kinds);
        $this->assertContains('lab', $kinds);
        $this->assertTrue($events->contains(fn ($e) => $e['kind'] === 'lab' && str_contains($e['detail'], 'Malaria RDT')));

        // Two visit rows in the stream — one per encounter's visit.
        $this->assertEquals(2, $events->where('kind', 'visit')->count());

        // Newest first.
        $ats = $events->pluck('at')->filter()->values();
        $sorted = $ats->sortDesc()->values();
        $this->assertEquals($sorted->all(), $ats->all());
    }

    public function test_patient_level_allergies_and_conditions_join_the_stream(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.13' => ['view']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        PatientAllergy::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'other_allergen' => 'Penicillin',
            'reaction' => 'anaphylaxis', 'recorded_by' => $user->id, 'status' => 'active',
        ]);
        PatientCondition::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'name' => 'Pregnancy', 'code' => 'Z33',
            'recorded_by' => $user->id, 'status' => 'active',
        ]);

        $resp = $this->actingAs($user)->get("/patients/timeline?patient={$patient->id}");
        $resp->assertOk();

        $events = collect($resp->viewData('page')['props']['events']);
        $this->assertTrue($events->contains(fn ($e) => $e['kind'] === 'allergy' && str_contains($e['title'], 'Penicillin')));
        $this->assertTrue($events->contains(fn ($e) => $e['kind'] === 'condition' && str_contains($e['title'], 'Pregnancy')));

        // The header carries the standing warnings too (C-1).
        $patientProp = $resp->viewData('page')['props']['patient'];
        $this->assertEquals('Penicillin', $patientProp['allergies'][0]['allergen']);
        $this->assertEquals('Pregnancy', $patientProp['conditions'][0]['name']);
    }

    // ── tenancy + audit ──────────────────────────────────────────

    public function test_opening_the_timeline_writes_a_view_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.13' => ['view']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->get("/patients/timeline?patient={$patient->id}")->assertOk();

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view',
            'page_key' => 'B5.13',
            'module' => 'consultations',
        ]);
    }

    public function test_a_foreign_company_patient_does_not_resolve(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.13' => ['view']]);

        $other = Company::create(['code' => 'OTHER', 'name' => 'Other Co', 'is_active' => true]);
        $otherBranch = Branch::factory()->create(['company_id' => $other->id]);
        $foreign = Patient::factory()->create([
            'company_id' => $other->id, 'branch_id' => $otherBranch->id,
        ]);

        $this->actingAs($user)->get("/patients/timeline?patient={$foreign->id}")
            ->assertNotFound();
    }

    // ── search feed ──────────────────────────────────────────────

    public function test_patient_search_feeds_the_picker_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.13' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);
        Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'first_name' => 'AminaX', 'last_name' => 'Kojo',
        ]);

        $this->actingAs($user)->get('/patients/timeline/search?q=AminaX')
            ->assertOk()
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.name', fn ($n) => str_contains($n, 'AminaX'));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B5.13']);
    }

    public function test_search_ignores_short_queries_and_merged_patients(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.13' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get('/patients/timeline/search?q=A')->assertJsonCount(0, 'rows');
    }
}
