<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\PatientContact;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B1.5 — NOK / guardian / guarantor contacts: CRUD, primary write-
 *  through to patients.nok_*, IDOR guards, audit, delete-blocking. */
class PatientContactTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $page = 'B1.5'): Role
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
            'name' => 'Jane Doe',
            'relationship_type_id' => RelationshipType::factory()->create([
                'company_id' => $user->company_id,
            ])->id,
            'phone' => '0912345678',
            'is_primary' => false,
            'is_guardian' => false,
            'is_guarantor' => false,
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->get("/patients/{$p->id}/contacts")->assertRedirect('/login');
        $this->post("/patients/{$p->id}/contacts", [])->assertRedirect('/login');
        $this->delete("/patients/{$p->id}/contacts/1")->assertRedirect('/login');
    }

    public function test_capabilities_are_denied_and_audited(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}/contacts")->assertForbidden();
        $this->actingAs($user)->post("/patients/{$p->id}/contacts", $this->payload($user))->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.5']);
    }

    public function test_view_does_not_imply_create(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}/contacts")->assertOk();
        $this->actingAs($user)->post("/patients/{$p->id}/contacts", $this->payload($user))
            ->assertForbidden();
        $this->assertSame(0, PatientContact::withoutGlobalScopes()->count());
    }

    public function test_contact_create_is_scoped_and_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->post("/patients/{$p->id}/contacts", $this->payload($user, [
            'is_guardian' => true,
        ]))->assertSessionHasNoErrors();

        $c = PatientContact::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($p->id, $c->patient_id);
        $this->assertSame('Jane Doe', $c->name);
        $this->assertSame($user->branch_id, $c->branch_id); // S-2
        $this->assertSame($user->company_id, $c->company_id);
        $this->assertTrue($c->is_guardian);
        $this->assertSame($user->id, $c->created_by);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B1.5', 'record_id' => $c->id,
        ]);
    }

    public function test_primary_contact_writes_through_to_patient_nok(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $p = $this->makePatient($user, ['nok_name' => 'Old Nok', 'nok_phone' => '0900000000']);
        $rel = RelationshipType::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post("/patients/{$p->id}/contacts", $this->payload($user, [
            'relationship_type_id' => $rel->id,
            'is_primary' => true,
        ]))->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('Jane Doe', $p->nok_name);
        $this->assertSame($rel->id, $p->nok_relationship_id);
        $this->assertSame('0912345678', $p->nok_phone);
    }

    public function test_only_one_primary_survives(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $p = $this->makePatient($user);

        $first = PatientContact::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'is_primary' => true,
        ]);

        // Promote a second contact via the primary endpoint.
        $second = PatientContact::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'name' => 'Second Kin', 'phone' => '0999999999',
        ]);
        $res = $this->actingAs($user)->patch("/patients/{$p->id}/contacts/{$second->id}/primary");
        $res->assertStatus(302)->assertSessionHasNoErrors();

        $this->assertFalse($first->fresh()->is_primary);
        $this->assertTrue($second->fresh()->is_primary);
        $this->assertSame('Second Kin', $p->fresh()->nok_name);
    }

    public function test_update_and_delete_are_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);
        $p = $this->makePatient($user);
        $c = PatientContact::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'name' => 'Before',
        ]);

        $this->actingAs($user)->put("/patients/{$p->id}/contacts/{$c->id}", $this->payload($user, [
            'name' => 'After Name',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('After Name', $c->fresh()->name);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B1.5', 'record_id' => $c->id,
        ]);

        $this->actingAs($user)->delete("/patients/{$p->id}/contacts/{$c->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('patient_contacts', ['id' => $c->id]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'delete', 'page_key' => 'B1.5', 'record_id' => $c->id,
        ]);
    }

    public function test_cross_company_relationship_type_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $p = $this->makePatient($user);

        $foreign = RelationshipType::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);

        $this->actingAs($user)->post("/patients/{$p->id}/contacts", $this->payload($user, [
            'relationship_type_id' => $foreign->id,
        ]))->assertSessionHasErrors('relationship_type_id');
        $this->assertSame(0, PatientContact::withoutGlobalScopes()->count());
    }

    public function test_contact_idor_and_scope_return_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);
        $p = $this->makePatient($user);
        $other = $this->makePatient($user);
        $c = PatientContact::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id,
        ]);

        // Contact under the WRONG patient → 404 (IDOR guard).
        $this->actingAs($user)->put("/patients/{$other->id}/contacts/{$c->id}", $this->payload($user))
            ->assertNotFound();
        $this->actingAs($user)->delete("/patients/{$other->id}/contacts/{$c->id}")
            ->assertNotFound();

        // Cross-facility patient → 404 (S-5).
        $cross = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $this->actingAs($user)->get("/patients/{$cross->id}/contacts")->assertNotFound();
    }

    public function test_patient_with_contacts_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $role = $this->grant($user, ['view']);
        // B1.3.void rides on the same role — deleting a patient.
        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B1.3'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => $c === 'void'])->all()
        ));
        $p = $this->makePatient($user);
        PatientContact::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id,
        ]);

        $this->actingAs($user)->delete("/patients/{$p->id}")->assertSessionHasErrors('delete');
        $this->assertNull($p->fresh()->deleted_at);
    }

    public function test_merged_patient_rejects_new_contacts(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $target = $this->makePatient($user);
        $merged = $this->makePatient($user, ['merged_into_id' => $target->id]);

        $this->actingAs($user)->post("/patients/{$merged->id}/contacts", $this->payload($user))
            ->assertStatus(409);
    }
}
