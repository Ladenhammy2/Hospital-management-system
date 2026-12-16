<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.12 — Relationship type master: gating, inverse pairing rules,
 *  in-use refusal, CRUD + audit, CSV export and validated import. */
class RelationshipTypeMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.12'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'ward',
            'name' => 'Ward',
            'inverse_id' => null,
            'can_be_nok' => true,
            'can_be_guarantor' => false,
            'description' => 'Test relationship',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/relationship-types')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = RelationshipType::factory()->create();

        $this->actingAs($user)->get('/masters/relationship-types')->assertForbidden();
        $this->actingAs($user)->post('/masters/relationship-types', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/relationship-types/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/relationship-types/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/relationship-types/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/relationship-types-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/relationship-types-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.12']);
    }

    public function test_index_shows_inverse_labels(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $parent = RelationshipType::factory()->create(['name' => 'Grandparent', 'company_id' => $user->company_id]);
        RelationshipType::factory()->create(['name' => 'Grandchild', 'inverse_id' => $parent->id, 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/relationship-types');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $row = collect($props['rows'])->firstWhere('name', 'Grandchild');
        $this->assertSame('Grandparent', $row['inverse']);
        $this->assertArrayHasKey('relationshipOptions', $props);
    }

    public function test_inverse_must_exist_within_company(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $foreign = RelationshipType::factory()->create();

        $this->actingAs($user)
            ->post('/masters/relationship-types', $this->payload(['inverse_id' => $foreign->id]))
            ->assertSessionHasErrors('inverse_id');
    }

    public function test_inverse_cannot_be_itself(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = RelationshipType::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/relationship-types/{$row->id}", $this->payload(['inverse_id' => $row->id]))
            ->assertSessionHasErrors('inverse_id');
    }

    public function test_type_referenced_as_inverse_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);

        $parent = RelationshipType::factory()->create(['name' => 'Parent', 'company_id' => $user->company_id]);
        RelationshipType::factory()->create(['name' => 'Child', 'inverse_id' => $parent->id, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->delete("/masters/relationship-types/{$parent->id}")
            ->assertSessionHasErrors('delete');

        $this->assertNull($parent->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.12']);
    }

    public function test_create_with_inverse_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $guardian = RelationshipType::factory()->create(['name' => 'Guardian', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/relationship-types', $this->payload(['inverse_id' => $guardian->id, 'can_be_guarantor' => true]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.relationship-types'));

        $row = RelationshipType::where('code', 'ward')->firstOrFail();
        $this->assertSame($guardian->id, $row->inverse_id);
        $this->assertTrue($row->can_be_nok);
        $this->assertTrue($row->can_be_guarantor);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.12', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = RelationshipType::factory()->create(['name' => 'Before', 'can_be_nok' => false, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/relationship-types/{$row->id}", $this->payload(['name' => 'After', 'can_be_nok' => true]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.12')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertFalse($entry->old_values['can_be_nok']);
        $this->assertTrue($entry->new_values['can_be_nok']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = RelationshipType::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/relationship-types/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/relationship-types/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/relationship-types/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_inverse_resolution(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        RelationshipType::factory()->create(['name' => 'Guardian', 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/relationship-types-export');
        $response->assertOk();
        $this->assertStringContainsString('inverse', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.12']);

        $commit = $this->actingAs($user)->post('/masters/relationship-types-import', [
            'file' => UploadedFile::fake()->createWithContent('r.csv',
                "code,name,inverse,can_be_nok,can_be_guarantor\nim1,Ward,Guardian,1,1\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $row = RelationshipType::where('code', 'im1')->firstOrFail();
        $this->assertTrue($row->can_be_guarantor);
        $this->assertSame('Guardian', $row->inverse->name);
    }
}
