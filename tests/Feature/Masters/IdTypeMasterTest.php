<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\IdType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.13 — ID type master: gating, document flags, CRUD + audit,
 *  CSV export and validated import. */
class IdTypeMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.13'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'vot',
            'name' => 'Voter Card',
            'format_pattern' => '^VOT-[0-9]+$',
            'example' => 'VOT-123456',
            'has_expiry' => true,
            'must_be_unique' => true,
            'accepted_for_insurance' => true,
            'description' => 'Test ID type',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/id-types')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = IdType::factory()->create();

        $this->actingAs($user)->get('/masters/id-types')->assertForbidden();
        $this->actingAs($user)->post('/masters/id-types', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/id-types/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/id-types/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/id-types/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/id-types-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/id-types-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.13']);
    }

    public function test_create_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/id-types', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.id-types'));

        $row = IdType::where('code', 'vot')->firstOrFail();
        $this->assertSame('^VOT-[0-9]+$', $row->format_pattern);
        $this->assertTrue($row->has_expiry);
        $this->assertTrue($row->must_be_unique);
        $this->assertTrue($row->accepted_for_insurance);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.13', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = IdType::factory()->create(['name' => 'Before', 'must_be_unique' => false, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/id-types/{$row->id}", $this->payload(['name' => 'After', 'must_be_unique' => true]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.13')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertFalse($entry->old_values['must_be_unique']);
        $this->assertTrue($entry->new_values['must_be_unique']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = IdType::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/id-types/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/id-types/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/id-types/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_flags(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        $response = $this->actingAs($user)->get('/masters/id-types-export');
        $response->assertOk();
        $this->assertStringContainsString('format_pattern', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.13']);

        $commit = $this->actingAs($user)->post('/masters/id-types-import', [
            'file' => UploadedFile::fake()->createWithContent('i.csv',
                "code,name,format_pattern,example,has_expiry,must_be_unique,accepted_for_insurance\nim1,Voter Card,^VOT,VOT-123,1,1,0\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $row = IdType::where('code', 'im1')->firstOrFail();
        $this->assertSame('^VOT', $row->format_pattern);
        $this->assertTrue($row->has_expiry);
        $this->assertFalse($row->accepted_for_insurance);
    }
}
