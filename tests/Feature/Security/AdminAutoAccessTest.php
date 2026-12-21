<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\ImagingModality;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Administrator default access (A1.1/I-9/S-9): admins hold every
 *  assignable target automatically — real pivot rows materialised by
 *  AdminAccess, not a check bypass — so new data can never orphan the
 *  admin account, and granting the role retro-fills everything. */
class AdminAutoAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(array $attrs = []): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active'] + $attrs);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id] + $attrs)->save();

        return $user;
    }

    protected function adminRole(User $user): Role
    {
        $role = Role::withoutCompanyScope(fn () => Role::where('company_id', $user->company_id)
            ->where('name', 'Administrator')->first());

        if (! $role) {
            $role = new Role;
            $role->forceFill([
                'name' => 'Administrator',
                'is_system' => true,
                'data_scope' => 'all',
                'active' => true,
                'company_id' => $user->company_id,
            ]);
            $role->save();
        }

        return $role;
    }

    protected function makeAdmin(): User
    {
        $admin = $this->makeUser();
        $admin->forceFill(['primary_role_id' => $this->adminRole($admin)->id])->save();

        return $admin->fresh();
    }

    protected function grant(User $user, string $pageKey, array $caps = ['view']): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'active' => true,
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    public function test_new_store_auto_assigns_company_administrators(): void
    {
        $admin = $this->makeAdmin();
        $other = $this->makeUser();

        $store = Store::factory()->create(['company_id' => $admin->company_id]);

        $this->assertTrue($store->assignedUsers()->where('users.id', $admin->id)->exists());
        $this->assertFalse($store->assignedUsers()->where('users.id', $other->id)->exists());
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'A1.1',
            'record_type' => Store::class, 'record_id' => $store->id,
        ]);
    }

    public function test_new_department_branch_and_modality_auto_assign_admin(): void
    {
        $admin = $this->makeAdmin();
        TenantContext::set($admin->company_id, $admin->branch_id);

        $dept = Department::factory()->create(['company_id' => $admin->company_id]);
        $branch = Branch::factory()->create(['company_id' => $admin->company_id]);
        $modality = ImagingModality::factory()->create();

        $this->assertTrue($admin->fresh()->departmentAccess->contains($dept));
        $this->assertTrue($admin->fresh()->facilities->contains($branch));
        $this->assertTrue($admin->fresh()->assignedModalities->contains($modality));
    }

    public function test_admin_created_via_user_form_gets_every_existing_target(): void
    {
        $actor = $this->makeAdmin();
        TenantContext::set($actor->company_id, $actor->branch_id);
        $adminRole = $actor->primaryRole;
        $store = Store::factory()->create(['company_id' => $actor->company_id]);
        $dept = Department::factory()->create(['company_id' => $actor->company_id]);
        $modality = ImagingModality::factory()->create();

        $this->actingAs($actor)->post('/users', [
            'name' => 'Second Admin', 'username' => 'admin2',
            'email' => 'admin2@clinic.test', 'password' => 'Temp0!Pass',
            'password_confirmation' => 'Temp0!Pass',
            'primary_role_id' => $adminRole->id, 'role_ids' => [$adminRole->id],
            'branch_id' => $actor->branch_id, 'facility_ids' => [$actor->branch_id],
            'department_ids' => [], 'status' => 'active',
        ])->assertRedirect(route('users.index'));

        $created = User::where('username', 'admin2')->first()->fresh();
        $this->assertTrue($created->isAdministrator());
        $this->assertTrue($created->assignedStores->contains($store));
        $this->assertTrue($created->departmentAccess->contains($dept));
        $this->assertTrue($created->facilities->contains($actor->branch));
        $this->assertTrue($created->assignedModalities->contains($modality));
    }

    public function test_promoting_user_to_admin_backfills_all_targets(): void
    {
        $actor = $this->makeAdmin();
        TenantContext::set($actor->company_id, $actor->branch_id);
        $adminRole = $actor->primaryRole;
        $store = Store::factory()->create(['company_id' => $actor->company_id]);
        $target = $this->makeUser(['username' => 'promoteme']);
        $target->forceFill(['branch_id' => $actor->branch_id])->save(); // user lookups are branch-scoped
        $this->grant($target, 'B1.2', ['view']);

        $this->actingAs($actor)->put("/users/{$target->id}", [
            'name' => $target->name, 'username' => $target->username,
            'email' => $target->email, 'phone' => null,
            'primary_role_id' => $adminRole->id, 'role_ids' => [$adminRole->id],
            'branch_id' => $target->branch_id, 'facility_ids' => [$target->branch_id],
            'department_ids' => [], 'store_ids' => [], 'imaging_modality_ids' => [],
            'status' => 'active',
        ])->assertRedirect(route('users.index'));

        $this->assertTrue($target->fresh()->isAdministrator());
        $this->assertTrue($target->fresh()->assignedStores->contains($store));
    }

    public function test_admin_membership_survives_an_edit_that_unticks_stores(): void
    {
        $actor = $this->makeAdmin();
        TenantContext::set($actor->company_id, $actor->branch_id);
        $adminRole = $actor->primaryRole;
        $store = Store::factory()->create(['company_id' => $actor->company_id]);
        $target = $this->makeAdmin()->forceFill([
            'username' => 'admin_target', 'branch_id' => $actor->branch_id,
        ]);
        $target->save();

        $this->actingAs($actor)->put("/users/{$target->id}", [
            'name' => $target->name, 'username' => $target->username,
            'email' => $target->email, 'phone' => null,
            'primary_role_id' => $adminRole->id, 'role_ids' => [$adminRole->id],
            'branch_id' => $target->branch_id, 'facility_ids' => [$target->branch_id],
            'department_ids' => [], 'store_ids' => [], 'imaging_modality_ids' => [],
            'status' => 'active',
        ])->assertRedirect(route('users.index'));

        // Administrators always hold every target — the unticked row re-grants.
        $this->assertTrue($target->fresh()->assignedStores->contains($store));
    }

    public function test_non_admin_users_get_no_auto_assignments(): void
    {
        $actor = $this->makeAdmin();
        TenantContext::set($actor->company_id, $actor->branch_id);
        $role = $this->grant($actor, 'A1.1', ['view', 'create']);
        $store = Store::factory()->create(['company_id' => $actor->company_id]);

        $this->actingAs($actor)->post('/users', [
            'name' => 'Plain Clerk', 'username' => 'clerk',
            'email' => 'clerk@clinic.test', 'password' => 'Temp0!Pass',
            'password_confirmation' => 'Temp0!Pass',
            'primary_role_id' => $role->id, 'role_ids' => [$role->id],
            'branch_id' => $actor->branch_id, 'facility_ids' => [$actor->branch_id],
            'department_ids' => [], 'store_ids' => [], 'status' => 'active',
        ])->assertRedirect(route('users.index'));

        $this->assertFalse(User::where('username', 'clerk')->first()->fresh()->assignedStores->contains($store));
    }

    public function test_admin_is_permitted_on_pages_with_no_seeded_permission_row(): void
    {
        $admin = $this->makeAdmin();
        $other = $this->makeUser();

        // A page key no role holds — deny-by-default for staff, always
        // allowed for the is_system Administrator.
        $this->assertTrue($admin->hasPermission('ZZ.9', 'view'));
        $this->assertTrue($admin->hasPermission('ZZ.9', 'approve'));
        $this->assertFalse($other->hasPermission('ZZ.9', 'view'));

        // Slugs cover every configured page — even those with no rows.
        $configured = collect(config('permissions.sections'))
            ->flatMap(fn (array $section) => array_keys($section['pages']));
        foreach ($configured->take(3) as $key) {
            $this->assertContains($key.'.view', $admin->permissionSlugs());
        }
        $this->assertNull($admin->permissionLimit('B10.2')); // unlimited
    }

    public function test_foreign_company_admin_is_not_attached(): void
    {
        $admin = $this->makeAdmin();
        $otherCompany = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $otherCompany->id]);

        $this->assertFalse($store->assignedUsers()->where('users.id', $admin->id)->exists());
    }
}
