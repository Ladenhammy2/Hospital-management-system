<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Designation;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.2 — Designation master: gating, CRUD + audit, category/
 *  seniority/clinical flags, facilities pivot + forBranch feed. */
class DesignationMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'password' => 'Str0ng!Passw0rd',
            'status' => 'active',
        ], $attrs));
    }

    protected function grant(User $user, string $pageKey, array $caps = ['view']): Role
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
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'DES-MO',
            'name' => 'Medical Officer',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'category' => 'medical',
            'seniority' => 'senior',
            'is_clinical' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/hr/designations')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $d = Designation::factory()->create();

        $this->actingAs($user)->get('/hr/designations')->assertForbidden();
        $this->actingAs($user)->post('/hr/designations', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/hr/designations/{$d->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/hr/designations/{$d->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.2']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view']);
        Designation::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/hr/designations')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/Designations'));
    }

    public function test_create_with_category_seniority_and_clinical_flag(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/designations', $this->payload())
            ->assertSessionHasNoErrors();

        $d = Designation::where('code', 'DES-MO')->firstOrFail();
        $this->assertSame('medical', $d->category);
        $this->assertSame('senior', $d->seniority);
        $this->assertTrue($d->is_clinical);
        $this->assertSame($user->company_id, $d->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.2']);
    }

    public function test_invalid_category_and_seniority_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/designations', $this->payload(['category' => 'bogus']))
            ->assertSessionHasErrors('category');

        $this->actingAs($user)
            ->post('/hr/designations', $this->payload(['seniority' => 'boss']))
            ->assertSessionHasErrors('seniority');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view', 'edit']);
        $d = Designation::factory()->create([
            'company_id' => $user->company_id,
            'category' => 'nursing',
        ]);

        $this->actingAs($user)
            ->put("/hr/designations/{$d->id}", $this->payload([
                'code' => $d->code, 'name' => $d->name,
                'category' => 'allied_health', 'is_clinical' => false,
            ]))
            ->assertSessionHasNoErrors();

        $d->refresh();
        $this->assertSame('allied_health', $d->category);
        $this->assertFalse($d->is_clinical);

        $entry = AuditEntry::where('page_key', 'A3.2')->where('action', 'update')
            ->latest('id')->firstOrFail();
        $this->assertSame('nursing', $entry->old_values['category']);
        $this->assertSame('allied_health', $entry->new_values['category']);
    }

    public function test_cross_tenant_record_cannot_be_updated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view', 'edit']);
        $foreign = Designation::factory()->create(); // other company

        $this->actingAs($user)
            ->put("/hr/designations/{$foreign->id}", $this->payload())
            ->assertNotFound();
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view', 'edit', 'void']);
        $d = Designation::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/hr/designations/{$d->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($d->fresh()->active);

        $this->actingAs($user)->delete("/hr/designations/{$d->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('designations', ['id' => $d->id]);

        $this->actingAs($user)->patch("/hr/designations/{$d->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($d->fresh()->deleted_at);
    }

    public function test_facilities_pivot_syncs_and_forbranch_narrows_feed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view', 'create']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/designations', $this->payload(['facility_ids' => [$branch->id]]))
            ->assertSessionHasNoErrors();

        $d = Designation::where('code', 'DES-MO')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $d->facilities->pluck('id')->all());

        // Unrestricted designation feeds every facility; restricted one
        // only feeds its granted facility.
        Designation::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, Designation::forBranch($branch->id)->get());
        $this->assertCount(1, Designation::forBranch($other->id)->get());
    }

    public function test_cross_tenant_facility_grant_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.2', ['view', 'create']);

        $foreignBranch = Branch::factory()->create(); // other company

        $this->actingAs($user)
            ->post('/hr/designations', $this->payload(['facility_ids' => [$foreignBranch->id]]))
            ->assertSessionHasErrors('facility_ids.0');
    }
}
