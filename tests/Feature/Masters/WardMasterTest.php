<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Bed;
use App\Models\BedCategory;
use App\Models\Company;
use App\Models\Department;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Ward;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2.3 — Ward master: gating, CRUD + audit, dept/bed-category FKs, beds guard. */
class WardMasterTest extends TestCase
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
        return array_merge([
            'code' => 'GEN-W',
            'name' => 'General Ward',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'department_id' => null,
            'bed_category_id' => null,
            'location' => 'Block C',
            'phone_extension' => '300',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/wards')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $ward = Ward::factory()->create();

        $this->actingAs($user)->get('/masters/wards')->assertForbidden();
        $this->actingAs($user)->post('/masters/wards', $this->payload($user))->assertForbidden();
        $this->actingAs($user)->put("/masters/wards/{$ward->id}", [])->assertForbidden();
        $this->actingAs($user)->patch("/masters/wards/{$ward->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/wards/{$ward->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.3']);
    }

    public function test_create_links_department_and_tariff_class(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.3', ['view', 'create', 'edit']);

        $dept = Department::factory()->create(['company_id' => $user->company_id]);
        $cat = BedCategory::factory()->create(['company_id' => $user->company_id]);
        $foreign = Department::factory()->create();
        $foreignCat = BedCategory::factory()->create();

        $this->actingAs($user)
            ->post('/masters/wards', $this->payload($user, ['department_id' => $foreign->id]))
            ->assertSessionHasErrors('department_id');
        $this->actingAs($user)
            ->post('/masters/wards', $this->payload($user, ['bed_category_id' => $foreignCat->id]))
            ->assertSessionHasErrors('bed_category_id');

        $this->actingAs($user)
            ->post('/masters/wards', $this->payload($user, [
                'department_id' => $dept->id, 'bed_category_id' => $cat->id,
            ]))
            ->assertSessionHasNoErrors();

        $ward = Ward::where('code', 'GEN-W')->firstOrFail();
        $this->assertSame($dept->id, $ward->department_id);
        $this->assertSame($cat->id, $ward->bed_category_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A2.3']);
    }

    public function test_delete_refused_when_beds_attached(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.3', ['view', 'void']);
        $ward = Ward::factory()->create(['company_id' => $user->company_id]);
        Bed::factory()->create(['company_id' => $user->company_id, 'ward_id' => $ward->id]);

        $this->actingAs($user)->delete("/masters/wards/{$ward->id}")
            ->assertSessionHasErrors('delete');

        $ward->beds()->delete();
        $this->actingAs($user)->delete("/masters/wards/{$ward->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('wards', ['id' => $ward->id]);
    }
}
