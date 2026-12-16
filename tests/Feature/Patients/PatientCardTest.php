<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B1.6 — ID card render: a patient-record read, gated and audited. */
class PatientCardTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view']): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B1.6'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function makePatient(User $user): Patient
    {
        return Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'patient_category_id' => PatientCategory::factory()->create([
                'company_id' => $user->company_id])->id,
            'nok_relationship_id' => RelationshipType::factory()->create([
                'company_id' => $user->company_id])->id,
        ]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->get("/patients/{$p->id}/card")->assertRedirect('/login');
    }

    public function test_view_denied_and_audited_without_permission(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}/card")->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.6']);
    }

    public function test_card_renders_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}/card")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Patients/Card')
                ->where('patient.mrn', $p->mrn)
                ->where('patient.id', $p->id));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B1.6', 'record_id' => $p->id,
        ]);
    }

    public function test_card_is_out_of_scope_for_other_facility(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $cross = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);

        $this->actingAs($user)->get("/patients/{$cross->id}/card")->assertNotFound();
    }
}
