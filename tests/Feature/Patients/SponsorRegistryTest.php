<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\PatientSponsor;
use App\Models\PriceList;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B1.8 — sponsor registry: master-shape CRUD under the B1.8 page key,
 *  in-use delete guard, tenant scoping. Patient-side linking lives in
 *  PatientSponsorTest. */
class SponsorRegistryTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'B1.8'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function payload(User $user, array $overrides = []): array
    {
        return array_merge([
            'code' => 'NHIF',
            'name' => 'National Insurance',
            'sponsor_type' => 'insurer',
            'contact_person' => 'Desk Officer',
            'contact_phone' => '0900000001',
            'contact_email' => 'claims@nhif.example',
            'default_price_list_id' => PriceList::factory()->create([
                'company_id' => $user->company_id])->id,
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/sponsors')->assertRedirect('/login');
        $this->post('/masters/sponsors', [])->assertRedirect('/login');
    }

    public function test_capabilities_are_denied_and_audited(): void
    {
        $user = $this->makeUser();
        $row = Sponsor::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/masters/sponsors')->assertForbidden();
        $this->actingAs($user)->post('/masters/sponsors', $this->payload($user))->assertForbidden();
        $this->actingAs($user)->put("/masters/sponsors/{$row->id}", $this->payload($user))->assertForbidden();
        $this->actingAs($user)->delete("/masters/sponsors/{$row->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.8']);
    }

    public function test_create_is_scoped_and_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/masters/sponsors', $this->payload($user))
            ->assertSessionHasNoErrors();

        $s = Sponsor::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($user->company_id, $s->company_id);
        $this->assertSame('insurer', $s->sponsor_type);
        $this->assertSame($user->id, $s->created_by);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B1.8', 'record_id' => $s->id,
        ]);
    }

    public function test_update_status_delete_restore_are_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);
        $s = Sponsor::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->put("/masters/sponsors/{$s->id}", $this->payload($user, [
            'code' => $s->code, 'name' => 'Renamed Sponsor',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('Renamed Sponsor', $s->fresh()->name);

        $this->actingAs($user)->patch("/masters/sponsors/{$s->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($s->fresh()->active);

        $this->actingAs($user)->delete("/masters/sponsors/{$s->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('sponsors', ['id' => $s->id]);

        $this->actingAs($user)->patch("/masters/sponsors/{$s->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($s->fresh()->deleted_at);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'delete', 'page_key' => 'B1.8', 'record_id' => $s->id,
        ]);
    }

    public function test_cross_company_price_list_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $foreign = PriceList::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);

        $this->actingAs($user)->post('/masters/sponsors', $this->payload($user, [
            'default_price_list_id' => $foreign->id,
        ]))->assertSessionHasErrors('default_price_list_id');
    }

    public function test_sponsor_with_links_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        $s = Sponsor::factory()->create(['company_id' => $user->company_id]);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_category_id' => PatientCategory::factory()->create(['company_id' => $user->company_id])->id,
            'nok_relationship_id' => RelationshipType::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'sponsor_id' => $s->id,
        ]);

        // D-7 — referenced: refused + audited denied.
        $this->actingAs($user)->delete("/masters/sponsors/{$s->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNull($s->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B1.8', 'record_id' => $s->id,
        ]);
    }
}
