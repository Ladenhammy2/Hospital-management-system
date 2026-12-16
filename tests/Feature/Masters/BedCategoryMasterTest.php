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

/** A2.6 — Bed category master: gating, CRUD + audit, rate, delete guard. */
class BedCategoryMasterTest extends TestCase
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
            'code' => 'PVT',
            'name' => 'Private',
            'description' => 'Private wing tariff',
            'display_order' => 2,
            'active' => true,
            'daily_rate' => 15000,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/bed-categories')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $cat = BedCategory::factory()->create();

        $this->actingAs($user)->get('/masters/bed-categories')->assertForbidden();
        $this->actingAs($user)->post('/masters/bed-categories', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/bed-categories/{$cat->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/masters/bed-categories/{$cat->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.6']);
    }

    public function test_create_validates_rate_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.6', ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/bed-categories', $this->payload(['daily_rate' => -5]))
            ->assertSessionHasErrors('daily_rate');

        $this->actingAs($user)
            ->post('/masters/bed-categories', $this->payload())
            ->assertSessionHasNoErrors();

        $cat = BedCategory::where('code', 'PVT')->firstOrFail();
        $this->assertSame('15000.00', $cat->daily_rate);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A2.6']);
    }

    public function test_delete_refused_when_wards_or_beds_reference(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.6', ['view', 'void']);
        $cat = BedCategory::factory()->create(['company_id' => $user->company_id]);

        Ward::factory()->create(['company_id' => $user->company_id, 'bed_category_id' => $cat->id]);
        $this->actingAs($user)->delete("/masters/bed-categories/{$cat->id}")
            ->assertSessionHasErrors('delete');

        Ward::where('bed_category_id', $cat->id)->update(['bed_category_id' => null]);
        $bed = Bed::factory()->create(['company_id' => $user->company_id, 'bed_category_id' => $cat->id]);
        $this->actingAs($user)->delete("/masters/bed-categories/{$cat->id}")
            ->assertSessionHasErrors('delete');

        // Soft-deleted beds still block the category — restoring the
        // bed must never dangle the reference. forceDelete to release.
        $bed->forceDelete();
        $this->actingAs($user)->delete("/masters/bed-categories/{$cat->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('bed_categories', ['id' => $cat->id]);
    }
}
