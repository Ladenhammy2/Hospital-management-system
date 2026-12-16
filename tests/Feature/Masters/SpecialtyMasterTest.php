<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DoctorProfile;
use App\Models\Referrer;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Specialty;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.3 — Specialties & sub-specialties: gating, 2-level tree rules,
 *  CRUD + audit, delete guards (children/profiles/referrers), feeds. */
class SpecialtyMasterTest extends TestCase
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
            'code' => 'SP-GENMED',
            'name' => 'General Medicine',
            'description' => null,
            'level' => 'specialty',
            'parent_id' => null,
            'display_order' => 1,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/doctors/specialties')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = Specialty::factory()->create();

        $this->actingAs($user)->get('/doctors/specialties')->assertForbidden();
        $this->actingAs($user)->post('/doctors/specialties', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/doctors/specialties/{$row->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/doctors/specialties/{$row->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.3']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.3', ['view']);
        Specialty::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/doctors/specialties')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/Specialties'));
    }

    public function test_create_specialty_then_sub_specialty(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.3', ['view', 'create']);

        $this->actingAs($user)->post('/doctors/specialties', $this->payload())
            ->assertSessionHasNoErrors();
        $parent = Specialty::where('code', 'SP-GENMED')->firstOrFail();
        $this->assertSame('specialty', $parent->level);

        $this->actingAs($user)->post('/doctors/specialties', $this->payload([
            'code' => 'SP-CARD', 'name' => 'Cardiology',
            'level' => 'sub_specialty', 'parent_id' => $parent->id,
        ]))->assertSessionHasNoErrors();

        $sub = Specialty::where('code', 'SP-CARD')->firstOrFail();
        $this->assertSame($parent->id, $sub->parent_id);
        $this->assertSame([['id' => $parent->id, 'name' => 'General Medicine', 'level' => 'specialty']],
            $sub->ancestors());
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.3']);
    }

    public function test_tree_rules_are_enforced(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.3', ['view', 'create']);

        // Sub-specialty requires a parent.
        $this->actingAs($user)->post('/doctors/specialties', $this->payload([
            'level' => 'sub_specialty', 'parent_id' => null,
        ]))->assertSessionHasErrors('parent_id');

        // A specialty must not carry a parent.
        $parent = Specialty::factory()->create(['company_id' => $user->company_id]);
        $this->actingAs($user)->post('/doctors/specialties', $this->payload([
            'code' => 'SP-X1', 'name' => 'X1', 'parent_id' => $parent->id,
        ]))->assertSessionHasErrors('parent_id');

        // Parent of a sub-specialty must itself be top-level.
        $mid = Specialty::factory()->sub()->create();
        $this->actingAs($user)->post('/doctors/specialties', $this->payload([
            'code' => 'SP-X2', 'name' => 'X2',
            'level' => 'sub_specialty', 'parent_id' => $mid->id,
        ]))->assertSessionHasErrors('parent_id');

        // Cross-tenant parent rejected.
        $foreign = Specialty::factory()->create();
        $this->actingAs($user)->post('/doctors/specialties', $this->payload([
            'code' => 'SP-X3', 'name' => 'X3',
            'level' => 'sub_specialty', 'parent_id' => $foreign->id,
        ]))->assertSessionHasErrors('parent_id');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.3', ['view', 'edit']);
        $row = Specialty::factory()->create(['company_id' => $user->company_id, 'name' => 'Old Name']);

        $this->actingAs($user)->put("/doctors/specialties/{$row->id}", $this->payload([
            'code' => $row->code, 'name' => 'New Name',
        ]))->assertSessionHasNoErrors();

        $entry = AuditEntry::where('page_key', 'A3.3')->where('action', 'update')->latest('id')->firstOrFail();
        $this->assertSame('Old Name', $entry->old_values['name']);
        $this->assertSame('New Name', $entry->new_values['name']);
    }

    public function test_delete_is_refused_while_in_use(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.3', ['view', 'void']);

        // Guard 1: sub-specialties.
        $row = Specialty::factory()->create(['company_id' => $user->company_id]);
        Specialty::factory()->sub()->create([
            'company_id' => $user->company_id, 'parent_id' => $row->id,
        ]);
        $this->actingAs($user)->delete("/doctors/specialties/{$row->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNull($row->fresh()->deleted_at);
        $row->children()->forceDelete();

        // Guard 2: doctor profiles citing it.
        DoctorProfile::factory()->create(['specialty_id' => $row->id]);
        $this->actingAs($user)->delete("/doctors/specialties/{$row->id}")
            ->assertSessionHasErrors('delete');
        DoctorProfile::where('specialty_id', $row->id)->forceDelete();

        // Guard 3: referrers citing it — even in another company.
        Referrer::factory()->create(['specialty_id' => $row->id]);
        $this->actingAs($user)->delete("/doctors/specialties/{$row->id}")
            ->assertSessionHasErrors('delete');
        Referrer::where('specialty_id', $row->id)->forceDelete();

        $this->actingAs($user)->delete("/doctors/specialties/{$row->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('specialties', ['id' => $row->id]);
    }

    public function test_status_restore_and_facilities_scope(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.3', ['view', 'create', 'edit', 'void']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/doctors/specialties', $this->payload([
            'facility_ids' => [$branch->id],
        ]))->assertSessionHasNoErrors();
        $row = Specialty::where('code', 'SP-GENMED')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $row->facilities->pluck('id')->all());

        Specialty::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, Specialty::forBranch($branch->id)->get());
        $this->assertCount(1, Specialty::forBranch($other->id)->get());

        $this->actingAs($user)->patch("/doctors/specialties/{$row->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/doctors/specialties/{$row->id}")
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->patch("/doctors/specialties/{$row->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->deleted_at);
    }
}
