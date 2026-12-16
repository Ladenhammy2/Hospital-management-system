<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\EthnicGroup;
use App\Models\Location;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.9 — Ethnic group master: gating, self-referencing parent link
 *  (no self-parenting), region link to locations, in-use delete
 *  refusal, CRUD + audit, CSV export and validated import. */
class EthnicGroupMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        return User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
    }

    protected function grant(User $user, array $caps = ['view']): Role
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
            ['role_id' => $role->id, 'page_key' => 'A4.9'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'rek',
            'name' => 'Rek',
            'parent_id' => null,
            'region_id' => null,
            'description' => 'Test group',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/ethnic-groups')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = EthnicGroup::factory()->create();

        $this->actingAs($user)->get('/masters/ethnic-groups')->assertForbidden();
        $this->actingAs($user)->post('/masters/ethnic-groups', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/ethnic-groups/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/ethnic-groups/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/ethnic-groups/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/ethnic-groups-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/ethnic-groups-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.9']);
    }

    public function test_index_shows_parent_and_region_labels(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $region = Location::factory()->create(['name' => 'Bahr el Ghazal', 'level' => 'state', 'company_id' => $user->company_id]);
        $tribe = EthnicGroup::factory()->create(['name' => 'Dinka', 'company_id' => $user->company_id]);
        EthnicGroup::factory()->create(['name' => 'Rek', 'parent_id' => $tribe->id, 'region_id' => $region->id, 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/ethnic-groups');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $row = collect($props['rows'])->firstWhere('name', 'Rek');
        $this->assertSame('Dinka', $row['parent']);
        $this->assertSame('Bahr el Ghazal', $row['region']);
        $this->assertArrayHasKey('ethnicGroupOptions', $props);
        $this->assertArrayHasKey('regionOptions', $props);
    }

    public function test_parent_and_region_must_stay_inside_the_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $foreignGroup = EthnicGroup::factory()->create();
        $foreignRegion = Location::factory()->create();

        $this->actingAs($user)
            ->post('/masters/ethnic-groups', $this->payload(['parent_id' => $foreignGroup->id]))
            ->assertSessionHasErrors('parent_id');

        $this->actingAs($user)
            ->post('/masters/ethnic-groups', $this->payload(['region_id' => $foreignRegion->id]))
            ->assertSessionHasErrors('region_id');
    }

    public function test_parent_cannot_be_itself(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $group = EthnicGroup::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/ethnic-groups/{$group->id}", $this->payload(['parent_id' => $group->id]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_group_with_children_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);

        $tribe = EthnicGroup::factory()->create(['name' => 'Dinka', 'company_id' => $user->company_id]);
        EthnicGroup::factory()->create(['name' => 'Rek', 'parent_id' => $tribe->id, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->delete("/masters/ethnic-groups/{$tribe->id}")
            ->assertSessionHasErrors('delete');

        $this->assertNull($tribe->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.9']);
    }

    public function test_create_clan_under_tribe_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $tribe = EthnicGroup::factory()->create(['name' => 'Dinka', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/ethnic-groups', $this->payload(['parent_id' => $tribe->id]))
            ->assertSessionHasNoErrors();

        $row = EthnicGroup::where('code', 'rek')->firstOrFail();
        $this->assertSame($tribe->id, $row->parent_id);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.9', 'record_id' => $row->id,
        ]);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = EthnicGroup::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/ethnic-groups/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/ethnic-groups/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/ethnic-groups/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_import_resolves_parent_and_region_names(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        EthnicGroup::factory()->create(['name' => 'Dinka', 'company_id' => $user->company_id]);
        Location::factory()->create(['name' => 'Bahr el Ghazal', 'level' => 'state', 'company_id' => $user->company_id]);

        $csv = "code,name,parent,region\nim1,Rek,Dinka,Bahr el Ghazal\nim2,Lone,Atlantis,Nowhere\n";

        $preview = $this->actingAs($user)->post('/masters/ethnic-groups-import', [
            'file' => UploadedFile::fake()->createWithContent('g.csv', $csv),
            'dry_run' => '1',
        ]);

        $preview->assertOk();
        $rows = collect($preview->json('rows'));
        $this->assertTrue($rows->firstWhere('code', 'im1')['valid']);
        $this->assertFalse($rows->firstWhere('code', 'im2')['valid']);

        $commit = $this->actingAs($user)->post('/masters/ethnic-groups-import', [
            'file' => UploadedFile::fake()->createWithContent('g.csv',
                "code,name,parent,region\nim1,Rek,Dinka,Bahr el Ghazal\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $row = EthnicGroup::where('code', 'im1')->firstOrFail();
        $this->assertSame('Dinka', $row->parent->name);
        $this->assertSame('Bahr el Ghazal', $row->region->name);
    }
}
