<?php

namespace Tests\Feature\Roles;

use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleManagementTest extends TestCase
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
        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);

        $role = new Role();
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

    public function test_index_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/roles')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.2']);
    }

    public function test_admin_can_create_custom_role(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.2', ['view', 'create', 'edit', 'void']);

        $this->actingAs($admin)
            ->post('/roles', [
                'name' => 'Triage Officer',
                'data_scope' => 'department',
                'requires_mfa' => false,
                'active' => true,
                'landing_page' => '/dashboard',
            ])
            ->assertRedirect(route('roles.index'));

        $role = Role::where('name', 'Triage Officer')->first();
        $this->assertNotNull($role);
        $this->assertFalse($role->is_system);
        $this->assertSame('department', $role->data_scope);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A1.2', 'record_id' => $role->id]);
    }

    public function test_role_name_must_be_unique(): void
    {
        $admin = $this->makeUser();
        $existing = $this->grant($admin, 'A1.2', ['view', 'create', 'edit']);

        $this->actingAs($admin)
            ->post('/roles', ['name' => $existing->name, 'data_scope' => 'own'])
            ->assertSessionHasErrors('name');
    }

    public function test_system_role_cannot_be_deleted(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.2', ['view', 'void']);

        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $sys = new Role();
        $sys->forceFill(['name' => 'Administrator', 'is_system' => true, 'data_scope' => 'all', 'company_id' => $company->id]);
        $sys->save();

        $this->actingAs($admin)->delete("/roles/{$sys->id}");
        $this->assertDatabaseHas('roles', ['id' => $sys->id]);
    }

    public function test_role_with_users_cannot_be_deleted(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, 'A1.2', ['view', 'void']); // admin holds it as primary

        $this->actingAs($admin)->delete("/roles/{$role->id}");
        $this->assertDatabaseHas('roles', ['id' => $role->id]);
    }

    public function test_unused_custom_role_can_be_deleted(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.2', ['view', 'void']);

        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $role = new Role();
        $role->forceFill(['name' => 'Temp Role', 'is_system' => false, 'data_scope' => 'own', 'company_id' => $company->id]);
        $role->save();
        RolePermission::create(['role_id' => $role->id, 'page_key' => 'app.dashboard', 'can_view' => true]);

        $this->actingAs($admin)->delete("/roles/{$role->id}")
            ->assertRedirect(route('roles.index'));

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
        $this->assertDatabaseMissing('role_permissions', ['role_id' => $role->id]);
    }

    public function test_matrix_save_writes_only_registry_pages(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.3', ['view', 'edit']);
        $role = Role::where('id', $admin->primary_role_id)->first();

        // Anti-escalation: the actor may only grant caps it holds.
        RolePermission::create(['role_id' => $role->id, 'page_key' => 'B1.1', 'can_view' => true, 'can_create' => true, 'can_edit' => true]);
        RolePermission::create(['role_id' => $role->id, 'page_key' => 'A1.7', 'can_view' => true]);

        $this->actingAs($admin)->get("/roles/{$role->id}/permissions")->assertOk();

        $this->actingAs($admin)
            ->put("/roles/{$role->id}/permissions", [
                'permissions' => [
                    'B1.1' => ['view' => true, 'create' => true, 'edit' => true],
                    'A1.7' => ['view' => true],
                    'FAKE.PAGE' => ['view' => true, 'create' => true],
                ],
            ])
            ->assertRedirect(route('roles.index'));

        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $role->id, 'page_key' => 'B1.1',
            'can_view' => 1, 'can_create' => 1, 'can_edit' => 1, 'can_void' => 0,
        ]);
        $this->assertDatabaseHas('role_permissions', ['role_id' => $role->id, 'page_key' => 'A1.7', 'can_view' => 1]);
        // Bogus key is silently ignored.
        $this->assertDatabaseMissing('role_permissions', ['page_key' => 'FAKE.PAGE']);
    }

    public function test_matrix_unchecked_rows_are_removed_and_limits_saved(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.3', ['view', 'edit']);
        $role = Role::find($admin->primary_role_id);

        // Pre-existing grant on B2.1 gets removed when not resubmitted;
        // actor holds B9.3 view+approve so granting them is allowed.
        RolePermission::create(['role_id' => $role->id, 'page_key' => 'B2.1', 'can_view' => true]);
        RolePermission::create(['role_id' => $role->id, 'page_key' => 'B9.3', 'can_view' => true, 'can_approve' => true]);

        $this->actingAs($admin)
            ->put("/roles/{$role->id}/permissions", [
                'permissions' => [
                    'B9.3' => ['view' => true, 'approve' => true, 'limit' => '5000'],
                ],
            ]);

        $this->assertDatabaseMissing('role_permissions', ['role_id' => $role->id, 'page_key' => 'B2.1']);
        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $role->id, 'page_key' => 'B9.3', 'can_approve' => 1, 'limit_value' => 5000,
        ]);
    }

    public function test_permissions_matrix_denied_without_a13_permission(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, 'A1.2', ['view']); // A1.2 only, no A1.3

        $this->actingAs($admin)->get("/roles/{$role->id}/permissions")->assertForbidden();
        $this->actingAs($admin)->put("/roles/{$role->id}/permissions", [])->assertForbidden();
    }

    /** Helper: a seeded-style Administrator user (is_system Administrator role). */
    protected function makeAdministrator(): User
    {
        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $adminRole = new Role();
        $adminRole->forceFill(['name' => 'Administrator', 'is_system' => true, 'data_scope' => 'all', 'company_id' => $company->id]);
        $adminRole->save();

        $user = $this->makeUser();
        $user->forceFill(['primary_role_id' => $adminRole->id, 'company_id' => $company->id])->save();

        return $user;
    }

    public function test_non_admin_cannot_edit_system_role(): void
    {
        $editor = $this->makeUser();
        $this->grant($editor, 'A1.2', ['view', 'edit']);

        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $sys = new Role();
        $sys->forceFill(['name' => 'Nurse', 'is_system' => true, 'data_scope' => 'facility', 'requires_mfa' => true, 'company_id' => $company->id]);
        $sys->save();

        $this->actingAs($editor)
            ->put("/roles/{$sys->id}", [
                'name' => 'Nurse', 'data_scope' => 'all', 'requires_mfa' => false, 'active' => false,
            ])
            ->assertForbidden();

        $sys->refresh();
        $this->assertTrue((bool) $sys->requires_mfa); // MFA flag not weakened
        $this->assertTrue((bool) $sys->active);
    }

    public function test_administrator_can_edit_system_role(): void
    {
        $admin = $this->makeAdministrator();

        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $sys = new Role();
        $sys->forceFill(['name' => 'Nurse', 'is_system' => true, 'data_scope' => 'facility', 'company_id' => $company->id]);
        $sys->save();

        // Administrator role needs explicit A1.2.edit to pass the route gate.
        RolePermission::create(['role_id' => $admin->primary_role_id, 'page_key' => 'A1.2', 'can_view' => true, 'can_edit' => true]);

        $this->actingAs($admin)
            ->put("/roles/{$sys->id}", [
                'name' => 'Nurse', 'data_scope' => 'department', 'requires_mfa' => true, 'active' => true,
            ])
            ->assertRedirect(route('roles.index'));

        $this->assertSame('department', $sys->refresh()->data_scope);
    }

    public function test_non_admin_cannot_touch_system_role_matrix(): void
    {
        $editor = $this->makeUser();
        $this->grant($editor, 'A1.3', ['view', 'edit']);

        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $sys = new Role();
        $sys->forceFill(['name' => 'Receptionist', 'is_system' => true, 'data_scope' => 'facility', 'company_id' => $company->id]);
        $sys->save();

        $this->actingAs($editor)->get("/roles/{$sys->id}/permissions")->assertForbidden();
        $this->actingAs($editor)->put("/roles/{$sys->id}/permissions", [])->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.2']);
    }

    public function test_matrix_cannot_grant_capabilities_the_actor_lacks(): void
    {
        $editor = $this->makeUser();
        $role = $this->grant($editor, 'A1.3', ['view', 'edit']); // custom role, no is_system

        // Editor can view B1.1 but NOT create — must not grant create.
        RolePermission::create(['role_id' => $role->id, 'page_key' => 'B1.1', 'can_view' => true, 'can_create' => false]);

        $this->actingAs($editor)
            ->put("/roles/{$role->id}/permissions", [
                'permissions' => ['B1.1' => ['view' => true, 'create' => true]],
            ])
            ->assertSessionHasErrors('permissions');

        $this->assertDatabaseMissing('role_permissions', [
            'role_id' => $role->id, 'page_key' => 'B1.1', 'can_create' => 1,
        ]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.3']);
    }

    public function test_landing_page_rejects_external_url(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.2', ['view', 'create']);

        $this->actingAs($admin)
            ->post('/roles', [
                'name' => 'Redirecty', 'data_scope' => 'own',
                'landing_page' => 'https://evil.example.com/phish',
            ])
            ->assertSessionHasErrors('landing_page');

        $this->assertDatabaseMissing('roles', ['name' => 'Redirecty']);
    }
}
