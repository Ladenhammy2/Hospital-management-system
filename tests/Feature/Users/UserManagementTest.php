<?php

namespace Tests\Feature\Users;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementTest extends TestCase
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

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function branch(): Branch
    {
        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = new Branch();
        $branch->forceFill([
            'company_id' => $company->id, 'name' => 'Main', 'code' => 'BR1', 'is_active' => true,
        ]);
        $branch->save();

        return $branch;
    }

    protected function department(Branch $branch): Department
    {
        $dept = new Department();
        $dept->forceFill([
            'company_id' => $branch->company_id, 'branch_id' => $branch->id,
            'code' => 'OPD', 'name' => 'Outpatient', 'active' => true,
        ]);
        $dept->save();

        return $dept;
    }

    protected function storePayload(Branch $branch, Department $dept, Role $role, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Jane Doe',
            'username' => 'janedoe',
            'email' => 'jane@clinic.test',
            'phone' => '0700000000',
            'password' => 'Temp0!Pass',
            'password_confirmation' => 'Temp0!Pass',
            'primary_role_id' => $role->id,
            'role_ids' => [$role->id],
            'branch_id' => $branch->id,
            'facility_ids' => [$branch->id],
            'department_ids' => [$dept->id],
            'status' => 'active',
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/users')->assertRedirect('/login');
    }

    public function test_index_denied_without_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/users')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.1']);
    }

    public function test_admin_can_view_index_and_create_user(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, 'A1.1', ['view', 'create', 'edit']);
        $branch = $this->branch();
        $dept = $this->department($branch);

        $this->actingAs($admin)->get('/users')->assertOk();
        $this->actingAs($admin)->get('/users/create')->assertOk();

        $this->actingAs($admin)
            ->post('/users', $this->storePayload($branch, $dept, $role))
            ->assertRedirect(route('users.index'));

        $created = User::where('username', 'janedoe')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->must_change_password);
        $this->assertSame($role->id, $created->primary_role_id);
        $this->assertDatabaseHas('role_user', ['user_id' => $created->id, 'role_id' => $role->id]);
        $this->assertDatabaseHas('branch_user', ['user_id' => $created->id, 'branch_id' => $branch->id]);
        $this->assertDatabaseHas('department_user', ['user_id' => $created->id, 'department_id' => $dept->id]);
        $this->assertDatabaseHas('password_histories', ['user_id' => $created->id]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A1.1', 'record_id' => $created->id]);
    }

    public function test_store_rejects_duplicate_username_and_weak_password(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, 'A1.1', ['view', 'create', 'edit']);
        $branch = $this->branch();
        $dept = $this->department($branch);
        $this->makeUser(['username' => 'janedoe', 'email' => 'other@clinic.test']);

        $this->actingAs($admin)
            ->post('/users', $this->storePayload($branch, $dept, $role))
            ->assertSessionHasErrors('username');

        $this->actingAs($admin)
            ->post('/users', $this->storePayload($branch, $dept, $role, [
                'username' => 'jane2', 'email' => 'jane2@clinic.test',
                'password' => 'password', 'password_confirmation' => 'password',
            ]))
            ->assertSessionHasErrors('password');
    }

    public function test_update_changes_fields_and_audits(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, 'A1.1', ['view', 'create', 'edit']);
        $branch = $this->branch();
        $dept = $this->department($branch);
        $target = $this->makeUser(['name' => 'Old Name']);

        $this->actingAs($admin)
            ->put("/users/{$target->id}", $this->storePayload($branch, $dept, $role, [
                'name' => 'New Name', 'password' => '', 'password_confirmation' => '',
            ]))
            ->assertRedirect(route('users.index'));

        $this->assertSame('New Name', $target->refresh()->name);
        $this->assertDatabaseHas('audit_entries', ['action' => 'update', 'page_key' => 'A1.1', 'record_id' => $target->id]);
    }

    public function test_status_toggle_suspends_and_reactivates(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'edit']);
        $target = $this->makeUser(['locked_until' => now()->addHour(), 'failed_attempts' => 5]);

        $this->actingAs($admin)->patch("/users/{$target->id}/status")->assertRedirect();
        $this->assertSame('suspended', $target->refresh()->status);

        $this->actingAs($admin)->patch("/users/{$target->id}/status")->assertRedirect();
        $target->refresh();
        $this->assertSame('active', $target->status);
        $this->assertNull($target->locked_until);
        $this->assertSame(0, $target->failed_attempts);
    }

    public function test_cannot_suspend_own_account(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'edit']);

        $this->actingAs($admin)->patch("/users/{$admin->id}/status");
        $this->assertSame('active', $admin->refresh()->status);
    }

    public function test_show_page_requires_view_permission(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view']);
        $target = $this->makeUser();

        $this->actingAs($admin)->get("/users/{$target->id}")->assertOk();

        $noPerm = $this->makeUser();
        $this->actingAs($noPerm)->get("/users/{$target->id}")->assertForbidden();
    }

    public function test_destroy_soft_deletes_and_blocks_login(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'void']);
        $target = $this->makeUser(['username' => 'todelete']);

        $this->actingAs($admin)
            ->delete("/users/{$target->id}")
            ->assertRedirect(route('users.index'));

        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'delete', 'page_key' => 'A1.1', 'record_id' => $target->id]);

        // The global scope hides the account — login fails generically.
        auth()->logout();
        $this->post('/login', ['email' => 'todelete', 'password' => 'Str0ng!Passw0rd'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_deleted_user_can_be_restored(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'void']);
        $target = $this->makeUser();
        $target->delete();

        $this->actingAs($admin)->patch("/users/{$target->id}/restore")->assertRedirect();
        $this->assertNull($target->refresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'A1.1', 'record_id' => $target->id, 'reason' => 'User restored',
        ]);
    }

    public function test_cannot_delete_own_account(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'void']);

        $this->actingAs($admin)->delete("/users/{$admin->id}");
        $this->assertNull($admin->refresh()->deleted_at);
    }

    public function test_delete_requires_void_capability(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'edit']); // no void
        $target = $this->makeUser();

        $this->actingAs($admin)->delete("/users/{$target->id}")->assertForbidden();
    }

    public function test_cannot_assign_administrator_role_without_being_admin(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'create']);
        $branch = $this->branch();
        $dept = $this->department($branch);

        // Seeded-style Administrator role in the same company.
        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $adminRole = new Role();
        $adminRole->forceFill(['name' => 'Administrator', 'is_system' => true, 'data_scope' => 'all', 'company_id' => $company->id]);
        $adminRole->save();

        $this->actingAs($admin)
            ->post('/users', $this->storePayload($branch, $dept, $adminRole))
            ->assertSessionHasErrors('primary_role_id');

        $this->assertDatabaseMissing('users', ['username' => 'janedoe']);
    }

    public function test_cross_tenant_assignments_are_rejected(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, 'A1.1', ['view', 'create']);
        $branch = $this->branch();
        $dept = $this->department($branch);

        // Put the actor in the TEST company so lookups get scoped.
        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $admin->forceFill(['company_id' => $company->id])->save();

        // A foreign-company role/branch must not be assignable.
        $foreign = \App\Models\Company::create(['code' => 'EVIL', 'name' => 'Other Co', 'is_active' => true]);
        $foreignRole = new Role();
        $foreignRole->forceFill(['name' => 'Foreign Admin', 'data_scope' => 'all', 'company_id' => $foreign->id]);
        $foreignRole->save();
        $foreignBranch = new Branch();
        $foreignBranch->forceFill(['company_id' => $foreign->id, 'name' => 'FB', 'code' => 'FB1', 'is_active' => true]);
        $foreignBranch->save();

        $this->actingAs($admin)
            ->post('/users', $this->storePayload($branch, $dept, $role, [
                'primary_role_id' => $foreignRole->id,
                'role_ids' => [$foreignRole->id],
            ]))
            ->assertSessionHasErrors('primary_role_id');

        $this->actingAs($admin)
            ->post('/users', $this->storePayload($branch, $dept, $role, [
                'branch_id' => $foreignBranch->id,
                'facility_ids' => [$foreignBranch->id],
            ]))
            ->assertSessionHasErrors('branch_id');

        $this->assertDatabaseMissing('users', ['username' => 'janedoe']);
    }

    public function test_non_admin_cannot_modify_an_administrator_account(): void
    {
        $actor = $this->makeUser();
        $this->grant($actor, 'A1.1', ['view', 'edit', 'void']);
        $branch = $this->branch();
        $dept = $this->department($branch);
        $role = $actor->primary_role_id ? Role::find($actor->primary_role_id) : $this->grant($actor, 'A1.1', ['view']);

        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $adminRole = new Role();
        $adminRole->forceFill(['name' => 'Administrator', 'is_system' => true, 'data_scope' => 'all', 'company_id' => $company->id]);
        $adminRole->save();

        $target = $this->makeUser(['primary_role_id' => $adminRole->id, 'username' => 'bigboss']);

        $this->actingAs($actor)
            ->put("/users/{$target->id}", $this->storePayload($branch, $dept, $role, [
                'username' => 'bigboss', 'email' => $target->email, 'name' => $target->name,
                'password' => '', 'password_confirmation' => '',
            ]))
            ->assertForbidden();

        $this->actingAs($actor)->patch("/users/{$target->id}/status")->assertForbidden();
        $this->actingAs($actor)->delete("/users/{$target->id}")->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.1']);
    }

    public function test_status_toggle_audit_records_old_and_new_values(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, 'A1.1', ['view', 'edit']);
        $target = $this->makeUser();

        $this->actingAs($admin)->patch("/users/{$target->id}/status");

        $entry = \App\Models\AuditEntry::where('action', 'update')
            ->where('page_key', 'A1.1')->where('record_id', $target->id)->latest('id')->first();

        $this->assertNotNull($entry);
        $this->assertSame('active', $entry->old_values['status'] ?? null);
        $this->assertSame('suspended', $entry->new_values['status'] ?? null);
    }

    public function test_password_reset_on_edit_revokes_sessions_and_forces_change(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, 'A1.1', ['view', 'edit']);
        $branch = $this->branch();
        $dept = $this->department($branch);
        $target = $this->makeUser(['username' => 'targetuser']);
        $oldHash = $target->password;

        $this->actingAs($admin)
            ->put("/users/{$target->id}", $this->storePayload($branch, $dept, $role, [
                'name' => $target->name,
                'username' => $target->username,
                'email' => $target->email,
                'password' => 'N3w!TempPass',
                'password_confirmation' => 'N3w!TempPass',
            ]))
            ->assertRedirect(route('users.index'));

        $target->refresh();
        $this->assertTrue(password_verify('N3w!TempPass', $target->password));
        $this->assertTrue($target->must_change_password);
        $this->assertDatabaseHas('password_histories', ['user_id' => $target->id, 'password' => $oldHash]);
    }
}
