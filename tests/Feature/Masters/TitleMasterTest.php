<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Gender;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Title;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * A4.2 — Title master: gating, CRUD + audit, gender link validation,
 * deactivate-vs-delete, CSV export and validated import.
 */
class TitleMasterTest extends TestCase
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
            'code' => 'hon',
            'name' => 'Honourable',
            'description' => 'Test title',
            'display_order' => 9,
            'active' => true,
            'gender_id' => null,
            'is_professional' => false,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/titles')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $title = Title::factory()->create();

        $this->actingAs($user)->get('/masters/titles')->assertForbidden();
        $this->actingAs($user)->post('/masters/titles', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/titles/{$title->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/titles/{$title->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/titles/{$title->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/titles-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/titles-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.2']);
    }

    public function test_index_lists_rows_with_gender_label(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view']);

        $gender = Gender::factory()->create(['name' => 'Male', 'company_id' => $user->company_id]);
        Title::factory()->create(['name' => 'Sir', 'gender_id' => $gender->id, 'is_professional' => true, 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/titles');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $row = collect($props['rows'])->firstWhere('name', 'Sir');

        $this->assertSame('Male', $row['gender']);
        $this->assertTrue($row['is_professional']);
        $this->assertSame($gender->id, $row['gender_id']);
        $this->assertArrayHasKey('genderOptions', $props);
    }

    public function test_create_validates_rules_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view', 'create']);

        Title::factory()->create(['code' => 'taken', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/titles', $this->payload(['code' => 'taken']))
            ->assertSessionHasErrors('code');

        // Blank code is valid — it mints from the MC-* sequence (D-10).
        $this->actingAs($user)
            ->post('/masters/titles', $this->payload(['code' => '', 'name' => '']))
            ->assertSessionHasErrors(['name']);

        $this->actingAs($user)
            ->post('/masters/titles', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.titles'));

        $title = Title::where('code', 'hon')->where('name', 'Honourable')->firstOrFail();
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.2', 'record_id' => $title->id,
        ]);
    }

    public function test_gender_link_must_stay_inside_the_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view', 'create']);

        $foreignGender = Gender::factory()->create(); // another company

        $this->actingAs($user)
            ->post('/masters/titles', $this->payload(['gender_id' => $foreignGender->id]))
            ->assertSessionHasErrors('gender_id');

        $ownGender = Gender::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/titles', $this->payload(['gender_id' => $ownGender->id]))
            ->assertSessionHasNoErrors();
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view', 'edit']);

        $title = Title::factory()->create(['name' => 'Before', 'is_professional' => false, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/titles/{$title->id}", $this->payload(['name' => 'After', 'is_professional' => true]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.2')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertFalse($entry->old_values['is_professional']);
        $this->assertTrue($entry->new_values['is_professional']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view', 'edit', 'void']);

        $title = Title::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/titles/{$title->id}/status")->assertRedirect();
        $this->assertFalse($title->fresh()->active);

        $this->actingAs($user)->delete("/masters/titles/{$title->id}")->assertRedirect();
        $this->assertSoftDeleted($title);
        $this->assertDatabaseHas('audit_entries', ['action' => 'delete', 'page_key' => 'A4.2']);

        $this->actingAs($user)->patch("/masters/titles/{$title->id}/restore")->assertRedirect();
        $this->assertNull($title->fresh()->deleted_at);
    }

    public function test_export_streams_csv_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view', 'export']);

        Title::factory()->create(['code' => 'xt', 'name' => 'Exported', 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/titles-export');
        $response->assertOk();
        $this->assertStringContainsString('xt', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.2']);
    }

    public function test_import_dry_run_and_commit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view', 'create']);

        Gender::factory()->create(['name' => 'Male', 'company_id' => $user->company_id]);

        $csv = "code,name,gender,is_professional\nim1,Imam,Male,1\nim2,Badgender,Alien,0\n";

        $preview = $this->actingAs($user)->post('/masters/titles-import', [
            'file' => UploadedFile::fake()->createWithContent('t.csv', $csv),
            'dry_run' => '1',
        ]);

        $preview->assertOk();
        $rows = collect($preview->json('rows'));
        $this->assertTrue($rows->firstWhere('code', 'im1')['valid']);
        $this->assertFalse($rows->firstWhere('code', 'im2')['valid']);

        $commit = $this->actingAs($user)->post('/masters/titles-import', [
            'file' => UploadedFile::fake()->createWithContent('t.csv', "code,name,gender\nim1,Imam,Male\n"),
        ]);

        $commit->assertOk()->assertJson(['imported' => 1]);
        $this->assertDatabaseHas('titles', [
            'code' => 'im1', 'name' => 'Imam',
            'gender_id' => Gender::where('name', 'Male')->value('id'),
        ]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'import', 'page_key' => 'A4.2']);
    }

    public function test_import_rejects_whole_file_when_any_row_is_invalid(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.2', ['view', 'create']);

        $csv = "code,name\nz1,Good\nz2,\n";

        $this->actingAs($user)->post('/masters/titles-import', [
            'file' => UploadedFile::fake()->createWithContent('t.csv', $csv),
        ])->assertStatus(422);

        $this->assertDatabaseMissing('titles', ['code' => 'z1']);
    }
}
