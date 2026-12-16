<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Language;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.10 — Language master: gating, iso_code + availability rules,
 *  CRUD + audit, CSV export and validated import. */
class LanguageMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.10'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'lot',
            'name' => 'Lotuko',
            'iso_code' => 'lot',
            'is_available' => true,
            'description' => 'Test language',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/languages')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = Language::factory()->create();

        $this->actingAs($user)->get('/masters/languages')->assertForbidden();
        $this->actingAs($user)->post('/masters/languages', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/languages/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/languages/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/languages/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/languages-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/languages-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.10']);
    }

    public function test_create_validates_iso_code_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/languages', $this->payload(['iso_code' => null]))
            ->assertSessionHasErrors('iso_code');

        $this->actingAs($user)
            ->post('/masters/languages', $this->payload(['iso_code' => 'l1']))
            ->assertSessionHasErrors('iso_code');

        $this->actingAs($user)
            ->post('/masters/languages', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.languages'));

        $row = Language::where('code', 'lot')->firstOrFail();
        $this->assertTrue($row->is_available);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.10', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = Language::factory()->create(['name' => 'Before', 'is_available' => false, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/languages/{$row->id}", $this->payload(['name' => 'After', 'is_available' => true]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.10')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertFalse($entry->old_values['is_available']);
        $this->assertTrue($entry->new_values['is_available']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = Language::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/languages/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/languages/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/languages/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_availability(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        $response = $this->actingAs($user)->get('/masters/languages-export');
        $response->assertOk();
        $this->assertStringContainsString('iso_code', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.10']);

        $commit = $this->actingAs($user)->post('/masters/languages-import', [
            'file' => UploadedFile::fake()->createWithContent('l.csv',
                "code,name,iso_code,is_available\nim1,Lotuko,lot,1\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $row = Language::where('code', 'im1')->firstOrFail();
        $this->assertSame('lot', $row->iso_code);
        $this->assertTrue($row->is_available);
    }
}
