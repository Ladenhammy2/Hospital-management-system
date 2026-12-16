<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Department;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2.7 — Cost center master: gating, CRUD + audit, parent, GL code,
 *  delete guard on departments posting to it. */
class CostCenterMasterTest extends TestCase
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
            'code' => 'CC-MED',
            'name' => 'Medical Services',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'parent_id' => null,
            'gl_code' => '5100-MED',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/cost-centers')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $cc = CostCenter::factory()->create();

        $this->actingAs($user)->get('/masters/cost-centers')->assertForbidden();
        $this->actingAs($user)->post('/masters/cost-centers', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/cost-centers/{$cc->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/masters/cost-centers/{$cc->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.7']);
    }

    public function test_create_with_parent_and_gl_code(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.7', ['view', 'create', 'edit']);

        $parent = CostCenter::factory()->create(['company_id' => $user->company_id, 'name' => 'Clinical Ops']);
        $foreign = CostCenter::factory()->create();

        $this->actingAs($user)
            ->post('/masters/cost-centers', $this->payload(['parent_id' => $foreign->id]))
            ->assertSessionHasErrors('parent_id');

        $this->actingAs($user)
            ->post('/masters/cost-centers', $this->payload(['parent_id' => $parent->id]))
            ->assertSessionHasNoErrors();

        $cc = CostCenter::where('code', 'CC-MED')->firstOrFail();
        $this->assertSame($parent->id, $cc->parent_id);
        $this->assertSame('5100-MED', $cc->gl_code);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A2.7']);
    }

    public function test_cannot_be_own_parent(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.7', ['view', 'create', 'edit']);
        $cc = CostCenter::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/cost-centers/{$cc->id}", $this->payload([
                'code' => $cc->code, 'name' => $cc->name, 'parent_id' => $cc->id,
            ]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_delete_refused_when_department_posts_to_it(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.7', ['view', 'void']);
        $cc = CostCenter::factory()->create(['company_id' => $user->company_id]);
        Department::factory()->create(['company_id' => $user->company_id, 'cost_center_id' => $cc->id]);

        $this->actingAs($user)->delete("/masters/cost-centers/{$cc->id}")
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.7']);

        Department::where('cost_center_id', $cc->id)->update(['cost_center_id' => null]);
        $this->actingAs($user)->delete("/masters/cost-centers/{$cc->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('cost_centers', ['id' => $cc->id]);
    }
}
