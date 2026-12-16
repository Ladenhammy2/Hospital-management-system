<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DoctorProfile;
use App\Models\ProfessionalCouncil;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.10 — Professional councils: gating, profession enum, CRUD +
 *  audit, doctor-profile delete guard, facilities feed. */
class ProfessionalCouncilMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'password' => 'Str0ng!Passw0rd',
            'status' => 'active',
        ], $attrs));
    }

    protected function grant(User $user, array $caps = ['view']): Role
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);

        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $company->id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'A3.10'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'PC-KMPDC',
            'name' => 'Kenya Medical Practitioners & Dentists Council',
            'description' => null,
            'profession' => 'medical',
            'display_order' => 1,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/doctors/councils')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = ProfessionalCouncil::factory()->create();

        $this->actingAs($user)->get('/doctors/councils')->assertForbidden();
        $this->actingAs($user)->post('/doctors/councils', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/doctors/councils/{$row->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/doctors/councils/{$row->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.10']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        ProfessionalCouncil::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/doctors/councils')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/ProfessionalCouncils'));
    }

    public function test_create_with_profession_and_invalid_value_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/doctors/councils', $this->payload())
            ->assertSessionHasNoErrors();
        $row = ProfessionalCouncil::where('code', 'PC-KMPDC')->firstOrFail();
        $this->assertSame('medical', $row->profession);
        $this->assertSame('Medical', $row->professionLabel());
        $this->assertSame($user->company_id, $row->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.10']);

        $this->actingAs($user)->post('/doctors/councils', $this->payload([
            'code' => 'PC-X', 'name' => 'X', 'profession' => 'astrology',
        ]))->assertSessionHasErrors('profession');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $row = ProfessionalCouncil::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Old Council',
        ]);

        $this->actingAs($user)->put("/doctors/councils/{$row->id}", $this->payload([
            'code' => $row->code, 'name' => 'New Council',
        ]))->assertSessionHasNoErrors();

        $entry = AuditEntry::where('page_key', 'A3.10')->where('action', 'update')->latest('id')->firstOrFail();
        $this->assertSame('Old Council', $entry->old_values['name']);
        $this->assertSame('New Council', $entry->new_values['name']);
    }

    public function test_delete_is_refused_while_doctor_profiles_cite_it(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        $row = ProfessionalCouncil::factory()->create(['company_id' => $user->company_id]);

        // Cited even in another company → blocked (counted outside scope).
        DoctorProfile::factory()->create(['council_id' => $row->id]);
        $this->actingAs($user)->delete("/doctors/councils/{$row->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNull($row->fresh()->deleted_at);

        DoctorProfile::where('council_id', $row->id)->forceDelete();
        $this->actingAs($user)->delete("/doctors/councils/{$row->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('professional_councils', ['id' => $row->id]);
    }

    public function test_status_restore_and_facilities_scope(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit', 'void']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/doctors/councils', $this->payload([
            'facility_ids' => [$branch->id],
        ]))->assertSessionHasNoErrors();
        $row = ProfessionalCouncil::where('code', 'PC-KMPDC')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $row->facilities->pluck('id')->all());

        ProfessionalCouncil::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, ProfessionalCouncil::forBranch($branch->id)->get());
        $this->assertCount(1, ProfessionalCouncil::forBranch($other->id)->get());

        $this->actingAs($user)->patch("/doctors/councils/{$row->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->patch("/doctors/councils/{$row->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->deleted_at);
    }
}
