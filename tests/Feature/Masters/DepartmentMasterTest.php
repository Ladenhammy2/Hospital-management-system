<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Department;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A2.1 — Department master: gating, CRUD + audit, OPD/IPD flags,
 * parent grouping, facility scope, delete guard on staff/children.
 */
class DepartmentMasterTest extends TestCase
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
            'code' => 'OPD',
            'name' => 'Outpatient',
            'description' => 'Outpatient services',
            'display_order' => 1,
            'active' => true,
            'department_type' => 'clinical',
            'serves_opd' => true,
            'serves_ipd' => false,
            'parent_id' => null,
            'phone_extension' => '214',
            'location' => 'Block A',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/departments')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $dept = Department::factory()->create();

        $this->actingAs($user)->get('/masters/departments')->assertForbidden();
        $this->actingAs($user)->post('/masters/departments', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/departments/{$dept->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/departments/{$dept->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/departments/{$dept->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/departments-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/departments-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.1']);
    }

    public function test_index_lists_rows_with_parent_and_counts(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view']);

        $parent = Department::factory()->create(['name' => 'Medicine', 'company_id' => $user->company_id]);
        $child = Department::factory()->create([
            'name' => 'Gastroenterology', 'company_id' => $user->company_id, 'parent_id' => $parent->id,
        ]);
        $staff = User::factory()->create(['company_id' => $user->company_id]);
        $child->users()->attach($staff->id);

        $props = $this->actingAs($user)->get('/masters/departments')
            ->assertOk()->viewData('page')['props'];

        $row = collect($props['rows'])->firstWhere('name', 'Gastroenterology');
        $this->assertSame('Medicine', $row['parent_name']);
        $this->assertSame(1, $row['staff_count']);
        $this->assertArrayHasKey('departmentOptions', $props);
    }

    public function test_create_validates_type_and_parent_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view', 'create']);
        $foreign = Department::factory()->create(); // another company

        $this->actingAs($user)
            ->post('/masters/departments', $this->payload(['department_type' => 'weird']))
            ->assertSessionHasErrors('department_type');

        $this->actingAs($user)
            ->post('/masters/departments', $this->payload(['parent_id' => $foreign->id]))
            ->assertSessionHasErrors('parent_id');

        $this->actingAs($user)
            ->post('/masters/departments', $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('departments', ['code' => 'OPD', 'department_type' => 'clinical']);
    }

    public function test_department_cannot_be_its_own_parent(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view', 'create', 'edit']);
        $dept = Department::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/departments/{$dept->id}", $this->payload([
                'code' => $dept->code, 'name' => $dept->name, 'parent_id' => $dept->id,
            ]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_create_update_status_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view', 'create', 'edit']);

        $parent = Department::factory()->create(['name' => 'Medicine', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/departments', $this->payload(['parent_id' => $parent->id, 'serves_ipd' => true]))
            ->assertSessionHasNoErrors();

        $dept = Department::where('code', 'OPD')->firstOrFail();
        $this->assertTrue($dept->serves_ipd);
        $this->assertSame($parent->id, $dept->parent_id);

        $entry = AuditEntry::where('action', 'create')->where('page_key', 'A2.1')->latest('id')->first();
        $this->assertSame('Medicine', $entry->new_values['parent']);

        $this->actingAs($user)
            ->put("/masters/departments/{$dept->id}", $this->payload([
                'code' => 'OPD', 'name' => 'Outpatient Renamed', 'parent_id' => null,
            ]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A2.1')->latest('id')->first();
        $this->assertSame('Medicine', $entry->old_values['parent']);
        $this->assertNull($entry->new_values['parent']);

        $this->actingAs($user)->patch("/masters/departments/{$dept->id}/status");
        $this->assertFalse($dept->fresh()->active);
    }

    public function test_delete_refused_when_staff_or_children_attached(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view', 'void']);

        $dept = Department::factory()->create(['company_id' => $user->company_id]);

        // Child department attached → in use.
        Department::factory()->create(['company_id' => $user->company_id, 'parent_id' => $dept->id]);
        $this->actingAs($user)->delete("/masters/departments/{$dept->id}")
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('departments', ['id' => $dept->id, 'deleted_at' => null]);

        // Staff assigned → in use (count even from another branch's users).
        Department::where('parent_id', $dept->id)->delete();
        $otherBranchUser = User::factory()->create(['company_id' => $user->company_id]);
        $dept->users()->attach($otherBranchUser->id);
        $this->actingAs($user)->delete("/masters/departments/{$dept->id}")
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'A2.1',
        ]);

        // Clean dept deletes fine.
        $dept->users()->detach();
        $this->actingAs($user)->delete("/masters/departments/{$dept->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('departments', ['id' => $dept->id]);
    }

    public function test_facility_pivot_syncs_on_save(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view', 'create', 'edit']);
        $branch = \App\Models\Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/departments', $this->payload(['facility_ids' => [$branch->id]]))
            ->assertSessionHasNoErrors();

        $dept = Department::where('code', 'OPD')->firstOrFail();
        $this->assertSame([$branch->id], $dept->facilities()->pluck('branches.id')->all());

        // forBranch: restricted dept is invisible to other facilities.
        $scoped = Department::query()->forBranch(99999)->pluck('id');
        $this->assertFalse($scoped->contains($dept->id));
        $this->assertTrue(Department::query()->forBranch($branch->id)->pluck('id')->contains($dept->id));
    }

    public function test_soft_deleted_row_restores(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view', 'void']);
        $dept = Department::factory()->create(['company_id' => $user->company_id]);
        $dept->delete();

        $this->actingAs($user)->patch("/masters/departments/{$dept->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($dept->fresh()->deleted_at);
    }
}
