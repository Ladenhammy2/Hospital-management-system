<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Department;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2.8 — Store master: gating, CRUD + audit, type/parent/department, sub-store guard. */
class StoreMasterTest extends TestCase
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
            'code' => 'MAIN-ST',
            'name' => 'Main Store',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'store_type' => 'main',
            'parent_id' => null,
            'department_id' => null,
            'location' => 'Basement, Block A',
            'phone_extension' => null,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/stores')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $store = Store::factory()->create();

        $this->actingAs($user)->get('/masters/stores')->assertForbidden();
        $this->actingAs($user)->post('/masters/stores', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/stores/{$store->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/masters/stores/{$store->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.8']);
    }

    public function test_create_links_substore_and_department(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.8', ['view', 'create', 'edit']);

        $main = Store::factory()->create(['company_id' => $user->company_id, 'name' => 'Central Stores']);
        $dept = Department::factory()->create(['company_id' => $user->company_id]);
        $foreign = Department::factory()->create();

        $this->actingAs($user)
            ->post('/masters/stores', $this->payload(['store_type' => 'vault']))
            ->assertSessionHasErrors('store_type');
        $this->actingAs($user)
            ->post('/masters/stores', $this->payload(['department_id' => $foreign->id]))
            ->assertSessionHasErrors('department_id');

        $this->actingAs($user)
            ->post('/masters/stores', $this->payload([
                'store_type' => 'pharmacy', 'parent_id' => $main->id, 'department_id' => $dept->id,
            ]))
            ->assertSessionHasNoErrors();

        $store = Store::where('code', 'MAIN-ST')->firstOrFail();
        $this->assertSame('pharmacy', $store->store_type);
        $this->assertSame($main->id, $store->parent_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A2.8']);
    }

    public function test_delete_refused_when_substores_attached(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.8', ['view', 'void']);
        $store = Store::factory()->create(['company_id' => $user->company_id]);
        Store::factory()->create(['company_id' => $user->company_id, 'parent_id' => $store->id]);

        $this->actingAs($user)->delete("/masters/stores/{$store->id}")
            ->assertSessionHasErrors('delete');

        Store::where('parent_id', $store->id)->delete();
        $this->actingAs($user)->delete("/masters/stores/{$store->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('stores', ['id' => $store->id]);
    }
}
