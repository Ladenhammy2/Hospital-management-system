<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** B1.2 — patient list: permission gating, facility scope, minimal
 *  columns, audited read. */
class PatientListTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'B1.2'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/patients')->assertRedirect('/login');
    }

    public function test_view_denied_without_permission_and_audited(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/patients')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.2']);
    }

    public function test_list_shows_only_own_facility_patients(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $own = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'first_name' => 'Own', 'last_name' => 'Patient',
        ]);
        Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
            'first_name' => 'Other', 'last_name' => 'Facility',
        ]);
        Patient::factory()->create(['first_name' => 'Foreign', 'last_name' => 'Tenant']);

        $this->actingAs($user)->get('/patients')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Patients/Index')
                ->has('rows', 1)
                ->where('rows.0.mrn', $own->mrn)
                ->where('rows.0.name', 'Own Patient')
            );

        // The read itself is audited (U-2 / S-13).
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B1.2',
        ]);
    }

    public function test_merged_records_are_hidden(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $keep = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $merged = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $merged->forceFill(['merged_into_id' => $keep->id])->save();

        $this->actingAs($user)->get('/patients')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1)
                ->where('rows.0.mrn', $keep->mrn));
    }
}
