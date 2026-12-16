<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\PatientSponsor;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B1.8 — patient ↔ sponsor links: CRUD, single primary payer,
 *  validity windows, the B1.9 requires_sponsor unblock, IDOR/scope. */
class PatientSponsorTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $page = 'B1.8'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $page],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function addCap(User $user, string $page, array $caps): void
    {
        RolePermission::create(array_merge(
            ['role_id' => $user->primary_role_id, 'page_key' => $page],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));
    }

    protected function sponsor(User $user, array $overrides = []): Sponsor
    {
        return Sponsor::factory()->create(array_merge(
            ['company_id' => $user->company_id], $overrides));
    }

    protected function makePatient(User $user, array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'patient_category_id' => PatientCategory::factory()->create([
                'company_id' => $user->company_id])->id,
            'nok_relationship_id' => RelationshipType::factory()->create([
                'company_id' => $user->company_id])->id,
        ], $overrides));
    }

    protected function payload(User $user, array $overrides = []): array
    {
        return array_merge([
            'sponsor_id' => $this->sponsor($user)->id,
            'member_no' => 'MB-100200',
            'policy_no' => 'POL-9',
            'valid_from' => null,
            'valid_to' => null,
            'coverage_limit' => 5000,
            'is_primary' => true,
            'notes' => null,
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->get("/patients/{$p->id}/sponsors")->assertRedirect('/login');
        $this->post("/patients/{$p->id}/sponsors", [])->assertRedirect('/login');
    }

    public function test_capabilities_are_denied_and_audited(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}/sponsors")->assertForbidden();
        $this->actingAs($user)->post("/patients/{$p->id}/sponsors", $this->payload($user))
            ->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.8']);
    }

    public function test_link_create_is_scoped_and_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->post("/patients/{$p->id}/sponsors", $this->payload($user))
            ->assertSessionHasNoErrors();

        $link = PatientSponsor::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($p->id, $link->patient_id);
        $this->assertSame($user->branch_id, $link->branch_id); // S-2
        $this->assertSame($user->company_id, $link->company_id);
        $this->assertTrue($link->is_primary);
        $this->assertTrue($link->isCurrent()); // open dates = in force

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B1.8', 'record_id' => $link->id,
        ]);
    }

    public function test_only_one_primary_payer_survives(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $p = $this->makePatient($user);

        $first = PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'sponsor_id' => $this->sponsor($user)->id,
            'is_primary' => true,
        ]);
        $second = PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'sponsor_id' => $this->sponsor($user)->id,
        ]);

        $this->actingAs($user)->patch("/patients/{$p->id}/sponsors/{$second->id}/primary")
            ->assertSessionHasNoErrors();

        $this->assertFalse($first->fresh()->is_primary);
        $this->assertTrue($second->fresh()->is_primary);
    }

    public function test_validation_guards(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $p = $this->makePatient($user);

        // valid_to before valid_from.
        $this->actingAs($user)->post("/patients/{$p->id}/sponsors", $this->payload($user, [
            'valid_from' => '2027-01-01', 'valid_to' => '2026-01-01',
        ]))->assertSessionHasErrors('valid_to');

        // Deactivated sponsor can't be linked.
        $this->actingAs($user)->post("/patients/{$p->id}/sponsors", $this->payload($user, [
            'sponsor_id' => $this->sponsor($user, ['active' => false])->id,
        ]))->assertSessionHasErrors('sponsor_id');

        // Cross-company sponsor.
        $foreign = Sponsor::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);
        $this->actingAs($user)->post("/patients/{$p->id}/sponsors", $this->payload($user, [
            'sponsor_id' => $foreign->id,
        ]))->assertSessionHasErrors('sponsor_id');

        $this->assertSame(0, PatientSponsor::withoutGlobalScopes()->count());
    }

    public function test_expired_window_is_not_current(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $expired = PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'sponsor_id' => $this->sponsor($user)->id,
            'valid_from' => '2020-01-01', 'valid_to' => '2020-12-31',
        ]);
        $live = PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'sponsor_id' => $this->sponsor($user)->id,
            'valid_from' => now()->subMonth()->toDateString(), 'valid_to' => now()->addYear()->toDateString(),
        ]);

        $this->assertFalse($expired->isCurrent());
        $this->assertTrue($live->isCurrent());
        $this->assertSame($live->id, $p->sponsors()->current()->sole()->id);
    }

    public function test_b19_requires_sponsor_now_checks_links(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $this->addCap($user, 'B1.9', ['view', 'edit']);
        $p = $this->makePatient($user);
        $insured = PatientCategory::factory()->create([
            'company_id' => $user->company_id, 'requires_sponsor' => true,
        ]);

        // No coverage → still blocked.
        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $insured->id, 'reason' => 'r',
        ])->assertSessionHasErrors('patient_category_id');

        // Link coverage → the same change now applies.
        $this->actingAs($user)->post("/patients/{$p->id}/sponsors", $this->payload($user))
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $insured->id, 'reason' => 'Insurance verified',
        ])->assertSessionHasNoErrors();

        $this->assertSame($insured->id, $p->fresh()->patient_category_id);
    }

    public function test_link_idor_and_scope_return_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);
        $p = $this->makePatient($user);
        $other = $this->makePatient($user);
        $link = PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'sponsor_id' => $this->sponsor($user)->id,
        ]);

        // Link under the WRONG patient → 404 (IDOR guard).
        $this->actingAs($user)->delete("/patients/{$other->id}/sponsors/{$link->id}")
            ->assertNotFound();

        // Cross-facility patient → 404 (S-5).
        $cross = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $this->actingAs($user)->get("/patients/{$cross->id}/sponsors")->assertNotFound();
    }

    public function test_patient_with_links_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $this->addCap($user, 'B1.3', ['void']);
        $p = $this->makePatient($user);
        PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'sponsor_id' => $this->sponsor($user)->id,
        ]);

        $this->actingAs($user)->delete("/patients/{$p->id}")->assertSessionHasErrors('delete');
        $this->assertNull($p->fresh()->deleted_at);
    }

    public function test_merged_patient_rejects_new_links(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $target = $this->makePatient($user);
        $merged = $this->makePatient($user, ['merged_into_id' => $target->id]);

        $this->actingAs($user)->post("/patients/{$merged->id}/sponsors", $this->payload($user))
            ->assertStatus(409);
    }
}
