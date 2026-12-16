<?php

namespace Tests\Feature\Patients;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Gender;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** B1.3 — patient profile view/edit, deactivate/reactivate, soft
 *  delete + restore: gating, scope isolation, audit old/new. */
class PatientProfileTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'B1.3'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function makePatient(User $user, array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'first_name' => 'Juma', 'last_name' => 'Okello',
            'phone' => '+211912345678',
        ], $overrides));
    }

    /** Valid edit payload — mirrors the registration minimum data set. */
    protected function payload(User $user, array $overrides = []): array
    {
        $cid = $user->company_id;

        return array_merge([
            'first_name' => 'Akol',
            'last_name' => 'Deng',
            'gender_id' => Gender::factory()->create(['company_id' => $cid])->id,
            'dob' => '1988-06-01',
            'phone' => '+211977766655',
            'location_id' => Location::factory()->create(['company_id' => $cid, 'level' => 'village'])->id,
            'patient_category_id' => PatientCategory::factory()->create(['company_id' => $cid])->id,
            'nok_name' => 'Mary Deng',
            'nok_relationship_id' => RelationshipType::factory()->create(['company_id' => $cid])->id,
            'nok_phone' => '+211988877766',
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->get("/patients/{$p->id}")->assertRedirect('/login');
        $this->get("/patients/{$p->id}/edit")->assertRedirect('/login');
        $this->put("/patients/{$p->id}", [])->assertRedirect('/login');
        $this->patch("/patients/{$p->id}/status")->assertRedirect('/login');
        $this->delete("/patients/{$p->id}")->assertRedirect('/login');
        $this->patch("/patients/{$p->id}/restore")->assertRedirect('/login');
    }

    public function test_all_capabilities_are_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}")->assertForbidden();
        $this->actingAs($user)->get("/patients/{$p->id}/edit")->assertForbidden();
        $this->actingAs($user)->put("/patients/{$p->id}", $this->payload($user))->assertForbidden();
        $this->actingAs($user)->patch("/patients/{$p->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/patients/{$p->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.3']);
    }

    public function test_view_only_role_cannot_mutate(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}")->assertOk();
        $this->actingAs($user)->get("/patients/{$p->id}/edit")->assertForbidden();
        $this->actingAs($user)->put("/patients/{$p->id}", $this->payload($user))->assertForbidden();
        $this->actingAs($user)->patch("/patients/{$p->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/patients/{$p->id}")->assertForbidden();
    }

    public function test_profile_read_renders_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Patients/Show')
                ->where('patient.mrn', $p->mrn)
                ->where('patient.full_name', 'Juma Okello')
                ->has('locationPath')
                ->has('history')
            );

        // Every read of a patient record is audited (U-2).
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B1.3', 'record_id' => $p->id,
        ]);
    }

    public function test_patient_from_another_facility_is_not_found(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $other = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);

        // S-5: an out-of-scope record resolves 404, never 403.
        $this->actingAs($user)->get("/patients/{$other->id}")->assertNotFound();
        $this->actingAs($user)->get("/patients/{$other->id}/edit")->assertNotFound();
        $this->actingAs($user)->put("/patients/{$other->id}", $this->payload($user))->assertNotFound();
        $this->actingAs($user)->patch("/patients/{$other->id}/status")->assertNotFound();
        $this->actingAs($user)->delete("/patients/{$other->id}")->assertNotFound();
    }

    public function test_update_changes_fields_and_audits_old_new(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $p = $this->makePatient($user);
        $mrn = $p->mrn;
        $registeredAt = $p->registered_at;

        $this->actingAs($user)->put("/patients/{$p->id}", $this->payload($user))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('patients.show', $p->id));

        $p->refresh();
        $this->assertSame('Akol', $p->first_name);
        $this->assertSame('Deng', $p->last_name);
        $this->assertSame('+211977766655', $p->phone);

        // Identity fields are system-owned (Z-7) — never from the client.
        $this->assertSame($mrn, $p->mrn);
        $this->assertSame($registeredAt->toDateTimeString(), $p->registered_at->toDateTimeString());
        $this->assertSame($user->branch_id, $p->branch_id);

        $entry = AuditEntry::where('page_key', 'B1.3')->where('action', 'update')
            ->where('record_id', $p->id)->latest('id')->firstOrFail();
        $this->assertSame('Juma', $entry->old_values['first_name']);
        $this->assertSame('Akol', $entry->new_values['first_name']);
    }

    public function test_update_rejects_client_supplied_identity_fields(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $p = $this->makePatient($user);

        $mrn = $p->mrn;

        $this->actingAs($user)->put("/patients/{$p->id}", $this->payload($user, [
            'mrn' => 'MRN-HACKED', 'branch_id' => 999, 'status' => 'deceased',
            'merged_into_id' => 999, 'registered_at' => '2000-01-01',
        ]))->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame($mrn, $p->mrn);
        $this->assertSame('active', $p->status);
        $this->assertNull($p->merged_into_id);
        $this->assertSame($user->branch_id, $p->branch_id);
    }

    public function test_update_duplicate_check_fires_but_self_never_matches(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $other = $this->makePatient($user, [
            'first_name' => 'Akol', 'last_name' => 'Deng', 'dob' => '1988-06-01',
            'phone' => '+211900000009',
        ]);
        $p = $this->makePatient($user);

        // Editing INTO another patient's identity → duplicate warning.
        $this->actingAs($user)->put("/patients/{$p->id}", $this->payload($user))
            ->assertSessionHasErrors('duplicates');

        // A record never flags itself — $other already holds these values.
        $this->actingAs($user)->put("/patients/{$other->id}", $this->payload($user, [
            'phone' => '+211900000009',
        ]))->assertSessionHasNoErrors();

        $this->actingAs($user)->put("/patients/{$p->id}", $this->payload($user, [
            'allow_duplicate' => true,
        ]))->assertSessionHasNoErrors();
    }

    public function test_update_derives_estimated_dob(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->put("/patients/{$p->id}", $this->payload($user, [
            'dob' => null, 'estimated_age_years' => 45,
        ]))->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertTrue($p->dob_estimated);
        $this->assertSame(45, $p->estimated_age_years);
        $this->assertSame(today()->subYears(45)->toDateString(), $p->dob->toDateString());
    }

    public function test_status_toggle_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['edit']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->patch("/patients/{$p->id}/status")->assertSessionHasNoErrors();
        $this->assertSame('dormant', $p->refresh()->status);

        $entry = AuditEntry::where('page_key', 'B1.3')->where('record_id', $p->id)
            ->where('action', 'update')->latest('id')->firstOrFail();
        $this->assertSame('active', $entry->old_values['status']);
        $this->assertSame('dormant', $entry->new_values['status']);

        $this->actingAs($user)->patch("/patients/{$p->id}/status")->assertSessionHasNoErrors();
        $this->assertSame('active', $p->refresh()->status);
    }

    public function test_delete_soft_deletes_and_restore_brings_back(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->delete("/patients/{$p->id}")
            ->assertRedirect(route('patients.index'));
        $this->assertSoftDeleted('patients', ['id' => $p->id]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'delete', 'page_key' => 'B1.3', 'record_id' => $p->id,
        ]);

        // A trashed record is invisible to normal resolution…
        $this->actingAs($user)->get("/patients/{$p->id}")->assertNotFound();

        // …but restore brings it back, audited.
        $this->actingAs($user)->patch("/patients/{$p->id}/restore")->assertSessionHasNoErrors();
        $this->assertNull($p->refresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B1.3', 'record_id' => $p->id,
            'reason' => 'Restored',
        ]);
    }

    public function test_delete_refused_when_record_is_a_merge_target(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['void']);
        $keep = $this->makePatient($user);
        $merged = $this->makePatient($user);
        $merged->forceFill(['merged_into_id' => $keep->id])->save();

        $this->actingAs($user)->delete("/patients/{$keep->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNotNull(Patient::withoutGlobalScopes()->find($keep->id));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B1.3', 'record_id' => $keep->id,
        ]);
    }

    public function test_merged_record_cannot_be_edited_or_toggled(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['edit']);
        $keep = $this->makePatient($user);
        $merged = $this->makePatient($user);
        $merged->forceFill(['merged_into_id' => $keep->id])->save();

        $this->actingAs($user)->put("/patients/{$merged->id}", $this->payload($user))
            ->assertSessionHasErrors('mrn');
        $this->actingAs($user)->patch("/patients/{$merged->id}/status")
            ->assertSessionHasErrors('status');
        $this->assertSame('active', $merged->refresh()->status);
    }
}
