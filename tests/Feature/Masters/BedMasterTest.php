<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Bed;
use App\Models\BedCategory;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Ward;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2.5 — Bed master: gating, CRUD + audit, ward FK, category override, status enum. */
class BedMasterTest extends TestCase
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

    protected function payload(User $user, array $overrides = []): array
    {
        $ward = Ward::factory()->create(
            array_filter(['company_id' => $user->company_id])
        );

        return array_merge([
            'code' => 'B-01',
            'name' => 'Bed 01',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'ward_id' => $ward->id,
            'bed_category_id' => null,
            'status' => 'available',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/beds')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $bed = Bed::factory()->create();

        $this->actingAs($user)->get('/masters/beds')->assertForbidden();
        $this->actingAs($user)->post('/masters/beds', $this->payload($user))->assertForbidden();
        $this->actingAs($user)->put("/masters/beds/{$bed->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/masters/beds/{$bed->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.5']);
    }

    public function test_create_validates_ward_tenant_and_status(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.5', ['view', 'create']);

        $foreign = Ward::factory()->create();
        $this->actingAs($user)
            ->post('/masters/beds', $this->payload($user, ['ward_id' => $foreign->id]))
            ->assertSessionHasErrors('ward_id');

        $this->actingAs($user)
            ->post('/masters/beds', $this->payload($user, ['status' => 'discharged']))
            ->assertSessionHasErrors('status');

        $this->actingAs($user)
            ->post('/masters/beds', $this->payload($user))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A2.5']);
    }

    public function test_effective_category_inherits_ward_default(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.5', ['view', 'create']);

        $cat = BedCategory::factory()->create(['company_id' => $user->company_id, 'name' => 'Private']);
        $ward = Ward::factory()->create(['company_id' => $user->company_id, 'bed_category_id' => $cat->id]);

        // No override → inherits ward's class.
        $this->actingAs($user)
            ->post('/masters/beds', $this->payload($user, ['ward_id' => $ward->id]))
            ->assertSessionHasNoErrors();
        $bed = Bed::where('code', 'B-01')->firstOrFail();
        $this->assertSame('Private', $bed->effectiveCategory()?->name);

        // Index row shows the inherited class.
        $props = $this->actingAs($user)->get('/masters/beds')->assertOk()->viewData('page')['props'];
        $row = collect($props['rows'])->firstWhere('code', 'B-01');
        $this->assertSame('Private', $row['category_name']);
        $this->assertSame($ward->name, $row['ward_name']);
    }

    public function test_status_and_soft_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.5', ['view', 'edit', 'void']);
        $ward = Ward::factory()->create(['company_id' => $user->company_id]);
        $bed = Bed::factory()->create(['company_id' => $user->company_id, 'ward_id' => $ward->id]);

        $this->actingAs($user)
            ->put("/masters/beds/{$bed->id}", $this->payload($user, [
                'code' => $bed->code, 'name' => $bed->name,
                'ward_id' => $bed->ward_id, 'status' => 'maintenance',
            ]))
            ->assertSessionHasNoErrors();
        $this->assertSame('maintenance', $bed->fresh()->status);

        $this->actingAs($user)->delete("/masters/beds/{$bed->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('beds', ['id' => $bed->id]);
    }
}
