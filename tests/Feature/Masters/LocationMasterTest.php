<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Location;
use App\Models\Nationality;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.11 — Location hierarchy: gating, level/parent rules, circular
 *  guard, in-use refusal (children + nationalities), tree listing,
 *  children options endpoint, CSV export and validated import. */
class LocationMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.11'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'XX-TS',
            'name' => 'Test State',
            'level' => 'state',
            'parent_id' => null,
            'moh_code' => 'MOH-TS',
            'postal_code' => '81001',
            'latitude' => 4.85,
            'longitude' => 31.6,
            'description' => 'Test location',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/locations')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = Location::factory()->create();

        $this->actingAs($user)->get('/masters/locations')->assertForbidden();
        $this->actingAs($user)->get('/masters/locations-options')->assertForbidden();
        $this->actingAs($user)->post('/masters/locations', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/locations/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/locations/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/locations/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/locations-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/locations-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.11']);
    }

    public function test_parent_required_unless_country(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/locations', $this->payload(['parent_id' => null]))
            ->assertSessionHasErrors('parent_id');

        $this->actingAs($user)
            ->post('/masters/locations', $this->payload(['level' => 'country', 'parent_id' => 99]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_parent_must_be_one_level_above(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $country = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);
        $county = Location::factory()->create(['level' => 'county', 'company_id' => $user->company_id]);

        // county parent for a state is wrong — needs a country
        $this->actingAs($user)
            ->post('/masters/locations', $this->payload(['parent_id' => $county->id]))
            ->assertSessionHasErrors('parent_id');

        $this->actingAs($user)
            ->post('/masters/locations', $this->payload(['parent_id' => $country->id]))
            ->assertSessionHasNoErrors();
    }

    public function test_parent_is_company_scoped(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $foreign = Location::factory()->create(['level' => 'country']);

        $this->actingAs($user)
            ->post('/masters/locations', $this->payload(['parent_id' => $foreign->id]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_location_cannot_be_moved_under_its_descendant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $country = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);
        $state = Location::factory()->create(['level' => 'state', 'parent_id' => $country->id, 'company_id' => $user->company_id]);
        $county = Location::factory()->create(['level' => 'county', 'parent_id' => $state->id, 'company_id' => $user->company_id]);
        $otherCountry = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);

        // Moving the country under its own grandchild must be refused.
        $this->actingAs($user)
            ->put("/masters/locations/{$country->id}", $this->payload(['level' => 'county', 'parent_id' => $county->id]))
            ->assertSessionHasErrors('parent_id');

        // Moving it under an unrelated country is fine.
        $this->actingAs($user)
            ->put("/masters/locations/{$country->id}", $this->payload(['level' => 'state', 'parent_id' => $otherCountry->id]))
            ->assertSessionHasNoErrors();
    }

    public function test_location_with_children_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);

        $country = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);
        Location::factory()->create(['level' => 'state', 'parent_id' => $country->id, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->delete("/masters/locations/{$country->id}")
            ->assertSessionHasErrors('delete');

        $this->assertNull($country->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.11']);
    }

    public function test_location_used_by_nationality_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);

        $country = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);
        Nationality::factory()->create(['country_id' => $country->id, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->delete("/masters/locations/{$country->id}")
            ->assertSessionHasErrors('delete');

        $this->assertNull($country->fresh()->deleted_at);
    }

    /** Spec A4.11: a location with patients can't be deleted — the
     *  guard counts patients company-wide, across branches. */
    public function test_location_used_by_patient_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);

        $village = Location::factory()->create(['level' => 'village', 'company_id' => $user->company_id]);
        \App\Models\Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
            'location_id' => $village->id,
        ]);

        $this->actingAs($user)
            ->delete("/masters/locations/{$village->id}")
            ->assertSessionHasErrors('delete');

        $this->assertNull($village->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.11']);
    }

    public function test_index_carries_tree_columns(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $country = Location::factory()->create(['name' => 'Rootland', 'level' => 'country', 'company_id' => $user->company_id]);
        $state = Location::factory()->create(['name' => 'Childstate', 'level' => 'state', 'parent_id' => $country->id, 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/locations');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $row = collect($props['rows'])->firstWhere('id', $state->id);
        $this->assertSame('Rootland', $row['ancestors'][0]['name']);
        $parent = collect($props['rows'])->firstWhere('id', $country->id);
        $this->assertSame(1, $parent['children_count']);
        $this->assertSame(['country', 'state', 'county', 'payam', 'boma', 'village'], $props['meta']['tree']['levels']);
    }

    public function test_options_endpoint_returns_children_or_level(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $country = Location::factory()->create(['name' => 'Rootland', 'level' => 'country', 'company_id' => $user->company_id]);
        Location::factory()->create(['name' => 'State A', 'level' => 'state', 'parent_id' => $country->id, 'company_id' => $user->company_id]);
        Location::factory()->create(['name' => 'State B', 'level' => 'state', 'parent_id' => $country->id, 'company_id' => $user->company_id]);

        $children = $this->actingAs($user)->getJson("/masters/locations-options?parent={$country->id}");
        $children->assertOk();
        $this->assertContains('State A', array_column($children->json(), 'name'));
        $this->assertContains('State B', array_column($children->json(), 'name'));

        $level = $this->actingAs($user)->getJson('/masters/locations-options?level=state');
        $this->assertNotContains('Rootland', array_column($level->json(), 'name'));
    }

    public function test_create_state_under_country_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $country = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/locations', $this->payload(['parent_id' => $country->id]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.locations'));

        $row = Location::where('code', 'XX-TS')->firstOrFail();
        $this->assertSame('state', $row->level);
        $this->assertSame($country->id, $row->parent_id);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.11', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $country = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);
        $row = Location::factory()->create(['name' => 'Before', 'level' => 'state', 'parent_id' => $country->id, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/locations/{$row->id}", $this->payload(['name' => 'After', 'moh_code' => 'NEW-CODE', 'parent_id' => $country->id]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.11')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertSame('NEW-CODE', $entry->new_values['moh_code']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = Location::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/locations/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/locations/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/locations/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_parent_resolution(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        Location::factory()->create(['name' => 'Rootland', 'level' => 'country', 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/locations-export');
        $response->assertOk();
        $this->assertStringContainsString('path', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.11']);

        $commit = $this->actingAs($user)->post('/masters/locations-import', [
            'file' => UploadedFile::fake()->createWithContent('l.csv',
                "code,name,level,parent,moh_code\nim1,My State,state,Rootland,M-1\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $row = Location::where('code', 'im1')->firstOrFail();
        $this->assertSame('state', $row->level);
        $this->assertSame('Rootland', $row->parent->name);
        $this->assertSame('M-1', $row->moh_code);
    }
}
