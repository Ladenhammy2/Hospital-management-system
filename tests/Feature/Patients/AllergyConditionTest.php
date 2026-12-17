<?php

namespace Tests\Feature\Patients;

use App\Models\Allergen;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\ReactionSeverity;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.5 — the patient's permanent safety lists: catalogue-driven
 *  allergies (one active per allergen), chronic conditions on a
 *  live status map, cross-branch scoping, everything audited. */
class AllergyConditionTest extends TestCase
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

    protected function patient(User $user): Patient
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    protected function allergen(User $user, array $attrs = []): Allergen
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Allergen::factory()->create(array_merge(
            ['company_id' => $user->company_id], $attrs));
    }

    protected function severity(User $user, array $attrs = []): ReactionSeverity
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ReactionSeverity::factory()->create(array_merge(
            ['company_id' => $user->company_id], $attrs));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/patients/1/allergies')->assertRedirect('/login');
    }

    public function test_every_endpoint_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $allergy = PatientAllergy::factory()->create(['patient_id' => $patient->id]);
        $condition = PatientCondition::factory()->create(['patient_id' => $patient->id]);

        $this->actingAs($user)->get("/patients/{$patient->id}/allergies")->assertForbidden();
        $this->actingAs($user)->post("/patients/{$patient->id}/allergies", [])->assertForbidden();
        $this->actingAs($user)->post("/patients/{$patient->id}/conditions", [])->assertForbidden();
        $this->actingAs($user)->post("/patients/allergies/{$allergy->id}/resolve")->assertForbidden();
        $this->actingAs($user)->patch("/patients/conditions/{$condition->id}/status", ['status' => 'resolved'])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.5']);
    }

    public function test_page_renders_lists_and_options(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view']]);
        $patient = $this->patient($user);
        $allergen = $this->allergen($user);
        $this->severity($user);

        PatientAllergy::factory()->create([
            'patient_id' => $patient->id, 'allergen_id' => $allergen->id,
            'reaction' => 'hives',
        ]);
        PatientCondition::factory()->create([
            'patient_id' => $patient->id, 'name' => 'Hypertension',
        ]);

        $this->actingAs($user)->get("/patients/{$patient->id}/allergies")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Patients/Allergies')
                ->where('patient.mrn', $patient->mrn)
                ->has('allergies', 1)
                ->where('allergies.0.allergen', $allergen->name)
                ->has('conditions', 1)
                ->has('allergenOptions', 1)
                ->has('severityOptions', 1));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B5.5',
        ]);
    }

    public function test_add_allergy_from_catalogue(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'create']]);
        $patient = $this->patient($user);
        $allergen = $this->allergen($user);
        $severity = $this->severity($user);

        $this->actingAs($user)->post("/patients/{$patient->id}/allergies", [
            'allergen_id' => $allergen->id,
            'severity_id' => $severity->id,
            'reaction' => 'anaphylaxis',
            'noted_on' => '2020-01-15',
        ])->assertRedirect();

        $a = PatientAllergy::sole();
        $this->assertSame('active', $a->status);
        $this->assertSame($allergen->id, $a->allergen_id);
        $this->assertSame($severity->id, $a->severity_id);
        $this->assertSame($user->id, $a->recorded_by);
        $this->assertSame($user->company_id, $a->company_id);
        $this->assertSame($user->branch_id, $a->branch_id);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.5',
            'record_type' => PatientAllergy::class,
        ]);
    }

    public function test_other_allergen_required_without_catalogue_pick(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'create']]);
        $patient = $this->patient($user);

        // Neither allergen nor free text → rejected.
        $this->actingAs($user)->post("/patients/{$patient->id}/allergies", [])
            ->assertSessionHasErrors(['other_allergen']);

        $this->actingAs($user)->post("/patients/{$patient->id}/allergies", [
            'other_allergen' => 'Local herbal remedy',
            'reaction' => 'swelling',
        ])->assertRedirect();

        $a = PatientAllergy::sole();
        $this->assertNull($a->allergen_id);
        $this->assertSame('Local herbal remedy', $a->other_allergen);
        $this->assertSame('Local herbal remedy', $a->allergenName());
    }

    public function test_duplicate_active_allergy_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'create']]);
        $patient = $this->patient($user);
        $allergen = $this->allergen($user);

        PatientAllergy::factory()->create([
            'patient_id' => $patient->id, 'allergen_id' => $allergen->id,
        ]);

        $this->actingAs($user)->post("/patients/{$patient->id}/allergies", [
            'allergen_id' => $allergen->id,
        ])->assertSessionHasErrors(['allergen_id']);

        $this->assertSame(1, PatientAllergy::count());
    }

    public function test_resolved_allergy_allows_fresh_entry(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'create', 'edit']]);
        $patient = $this->patient($user);
        $allergen = $this->allergen($user);

        $old = PatientAllergy::factory()->create([
            'patient_id' => $patient->id, 'allergen_id' => $allergen->id,
            'status' => 'resolved', 'resolved_by' => $user->id, 'resolved_at' => now(),
        ]);

        // Resolved entries don't block a re-record (allergy re-confirmed).
        $this->actingAs($user)->post("/patients/{$patient->id}/allergies", [
            'allergen_id' => $allergen->id,
        ])->assertRedirect();

        $this->assertSame(2, PatientAllergy::count());
        $this->assertSame('resolved', $old->fresh()->status);
    }

    public function test_resolve_allergy_stamps_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'edit']]);
        $patient = $this->patient($user);
        $allergy = PatientAllergy::factory()->create(['patient_id' => $patient->id]);

        $this->actingAs($user)->post("/patients/allergies/{$allergy->id}/resolve", [
            'note' => 'ruled out by challenge test',
        ])->assertRedirect();

        $a = $allergy->fresh();
        $this->assertSame('resolved', $a->status);
        $this->assertSame($user->id, $a->resolved_by);
        $this->assertNotNull($a->resolved_at);
        $this->assertSame('ruled out by challenge test', $a->resolution_note);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.5',
            'record_type' => PatientAllergy::class,
        ]);
    }

    public function test_resolved_allergy_rejects_second_resolve(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'edit']]);
        $patient = $this->patient($user);
        $allergy = PatientAllergy::factory()->create([
            'patient_id' => $patient->id, 'status' => 'resolved',
            'resolved_by' => $user->id, 'resolved_at' => now(),
        ]);

        $this->actingAs($user)->post("/patients/allergies/{$allergy->id}/resolve")
            ->assertSessionHasErrors(['allergy']);
    }

    public function test_add_condition(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'create']]);
        $patient = $this->patient($user);

        $this->actingAs($user)->post("/patients/{$patient->id}/conditions", [
            'name' => '  Hypertension  ',
            'code' => 'I10',
            'diagnosed_on' => '2021-06-01',
        ])->assertRedirect();

        $c = PatientCondition::sole();
        $this->assertSame('Hypertension', $c->name); // trimmed
        $this->assertSame('I10', $c->code);
        $this->assertSame('active', $c->status);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.5',
            'record_type' => PatientCondition::class,
        ]);
    }

    public function test_duplicate_current_condition_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'create']]);
        $patient = $this->patient($user);

        PatientCondition::factory()->create([
            'patient_id' => $patient->id, 'name' => 'Diabetes mellitus',
        ]);

        $this->actingAs($user)->post("/patients/{$patient->id}/conditions", [
            'name' => 'diabetes mellitus', // case-insensitive dupe
        ])->assertSessionHasErrors(['name']);
    }

    public function test_condition_transitions_follow_the_map(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'edit']]);
        $patient = $this->patient($user);
        $condition = PatientCondition::factory()->create(['patient_id' => $patient->id]);

        // active → controlled
        $this->actingAs($user)->patch("/patients/conditions/{$condition->id}/status", [
            'status' => 'controlled',
        ])->assertRedirect();
        $this->assertSame('controlled', $condition->fresh()->status);

        // controlled → active (flare-up)
        $this->actingAs($user)->patch("/patients/conditions/{$condition->id}/status", [
            'status' => 'active',
        ])->assertRedirect();

        // active → resolved (stamps)
        $this->actingAs($user)->patch("/patients/conditions/{$condition->id}/status", [
            'status' => 'resolved', 'note' => 'surgically corrected',
        ])->assertRedirect();

        $c = $condition->fresh();
        $this->assertSame('resolved', $c->status);
        $this->assertSame($user->id, $c->resolved_by);
        $this->assertSame('surgically corrected', $c->resolution_note);

        // resolved is terminal — D-9.
        $this->actingAs($user)->patch("/patients/conditions/{$condition->id}/status", [
            'status' => 'active',
        ])->assertSessionHasErrors(['condition']);
    }

    public function test_foreign_company_allergen_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'create']]);
        $patient = $this->patient($user);

        $otherCompany = Company::factory()->create();
        TenantContext::set($otherCompany->id, null);
        $foreignAllergen = Allergen::factory()->create(['company_id' => $otherCompany->id]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post("/patients/{$patient->id}/allergies", [
            'allergen_id' => $foreignAllergen->id,
        ])->assertSessionHasErrors(['allergen_id']);

        $this->assertSame(0, PatientAllergy::count());
    }

    public function test_cross_branch_allergy_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.5' => ['view', 'edit']]);

        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        TenantContext::set($otherCompany->id, $otherBranch->id);
        $allergy = PatientAllergy::factory()->create([
            'patient_id' => Patient::factory()->create([
                'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id,
            ])->id,
        ]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post("/patients/allergies/{$allergy->id}/resolve")
            ->assertNotFound();
    }
}
