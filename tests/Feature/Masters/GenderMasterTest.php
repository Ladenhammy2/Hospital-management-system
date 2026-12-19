<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Gender;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * A4.1 — Gender master: gating, CRUD + audit, deactivate-vs-delete,
 * facility scope, CSV export and validated import.
 */
class GenderMasterTest extends TestCase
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
            'code' => 'NB',
            'standard_code' => 'O',
            'name' => 'Non-binary',
            'description' => 'Test gender',
            'display_order' => 5,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/genders')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $gender = Gender::factory()->create();

        $this->actingAs($user)->get('/masters/genders')->assertForbidden();
        $this->actingAs($user)->post('/masters/genders', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/genders/{$gender->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/genders/{$gender->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/genders/{$gender->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/genders-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/genders-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.1']);
    }

    public function test_index_lists_rows_including_inactive_and_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view']);

        Gender::factory()->create(['name' => 'Live', 'active' => true, 'company_id' => $user->company_id]);
        Gender::factory()->create(['name' => 'Dormant', 'active' => false, 'company_id' => $user->company_id]);
        Gender::factory()->create(['name' => 'Gone', 'company_id' => $user->company_id])->delete();

        $response = $this->actingAs($user)->get('/masters/genders');
        $response->assertOk();
        $rows = collect($response->viewData('page')['props']['rows']);

        $this->assertTrue($rows->contains('name', 'Live'));
        $this->assertTrue($rows->contains('name', 'Dormant'));
        $this->assertTrue($rows->contains('name', 'Gone'));
    }

    public function test_create_validates_uniqueness_and_required_fields(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'create']);

        Gender::factory()->create(['code' => 'NB', 'name' => 'Taken', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/genders', $this->payload(['code' => 'NB']))
            ->assertSessionHasErrors('code');

        $this->actingAs($user)
            ->post('/masters/genders', $this->payload(['name' => 'Taken']))
            ->assertSessionHasErrors('name');

        // Blank code is valid — it mints from the MC-* sequence (D-10).
        $this->actingAs($user)
            ->post('/masters/genders', $this->payload(['code' => '', 'standard_code' => '', 'name' => '']))
            ->assertSessionHasErrors(['standard_code', 'name']);
    }

    public function test_create_persists_facility_scope_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'create']);

        $branch = \App\Models\Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/genders', $this->payload(['facility_ids' => [$branch->id]]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.genders'));

        $gender = Gender::where('code', 'NB')->firstOrFail();
        $this->assertSame([$branch->id], $gender->facilities()->pluck('branches.id')->all());
        $this->assertSame($user->id, $gender->created_by);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.1', 'record_id' => $gender->id,
        ]);
    }

    public function test_facility_scope_cannot_escape_the_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'create']);

        $otherBranch = \App\Models\Branch::factory()->create(); // different company

        $this->actingAs($user)
            ->post('/masters/genders', $this->payload(['facility_ids' => [$otherBranch->id]]))
            ->assertSessionHasErrors('facility_ids.0');
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'edit']);

        $gender = Gender::factory()->create(['name' => 'Before', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/genders/{$gender->id}", $this->payload(['name' => 'After']))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.1')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
    }

    public function test_status_toggle_is_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'edit']);

        $gender = Gender::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/genders/{$gender->id}/status")->assertRedirect();
        $this->assertFalse($gender->fresh()->active);

        $this->actingAs($user)->patch("/masters/genders/{$gender->id}/status")->assertRedirect();
        $this->assertTrue($gender->fresh()->active);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'A4.1', 'reason' => 'Deactivated',
        ]);
    }

    public function test_delete_soft_deletes_and_restore_brings_back(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'edit', 'void']);

        $gender = Gender::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->delete("/masters/genders/{$gender->id}")->assertRedirect();
        $this->assertSoftDeleted($gender);
        $this->assertDatabaseHas('audit_entries', ['action' => 'delete', 'page_key' => 'A4.1']);

        $this->actingAs($user)->patch("/masters/genders/{$gender->id}/restore")->assertRedirect();
        $this->assertNull($gender->fresh()->deleted_at);
    }

    public function test_export_streams_csv_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'export']);

        Gender::factory()->create(['code' => 'X1', 'name' => 'Exported', 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/genders-export');
        $response->assertOk();
        $this->assertStringContainsString('code,name,description,display_order,active,standard_code', $response->streamedContent());
        $this->assertStringContainsString('X1', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.1']);
    }

    public function test_import_dry_run_reports_row_errors_without_writing(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'create']);

        Gender::factory()->create(['code' => 'DUP', 'company_id' => $user->company_id]);

        $csv = "code,standard_code,name,description,display_order,active\n"
            ."G1,O,Good one,,1,1\n"
            ."DUP,O,Clashes,,2,1\n"
            .",O,Missing code,,3,1\n";

        $response = $this->actingAs($user)->post('/masters/genders-import', [
            'file' => UploadedFile::fake()->createWithContent('g.csv', $csv),
            'dry_run' => '1',
        ]);

        $response->assertOk();
        $rows = collect($response->json('rows'));
        $this->assertTrue($rows->firstWhere('code', 'G1')['valid']);
        $this->assertFalse($rows->firstWhere('code', 'DUP')['valid']);
        // Blank code is valid — it allocates from the MC-* sequence at commit.
        $this->assertTrue($rows->firstWhere('code', '')['valid']);
        $this->assertDatabaseMissing('genders', ['code' => 'G1']); // preview wrote nothing
    }

    public function test_import_commits_valid_file_in_one_transaction(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'create']);

        $csv = "code,standard_code,name\nA1,O,First\nA2,U,Second\n";

        $response = $this->actingAs($user)->post('/masters/genders-import', [
            'file' => UploadedFile::fake()->createWithContent('g.csv', $csv),
            'dry_run' => '0',
        ]);

        $response->assertOk()->assertJson(['imported' => 2]);
        $this->assertDatabaseHas('genders', ['code' => 'A1', 'name' => 'First']);
        $this->assertDatabaseHas('genders', ['code' => 'A2', 'name' => 'Second']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'import', 'page_key' => 'A4.1']);
    }

    public function test_import_rejects_whole_file_when_any_row_is_invalid(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.1', ['view', 'create']);

        $csv = "code,standard_code,name\nB1,O,Good\nB2,,Bad\n";

        $response = $this->actingAs($user)->post('/masters/genders-import', [
            'file' => UploadedFile::fake()->createWithContent('g.csv', $csv),
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('genders', ['code' => 'B1']);
    }

    public function test_for_branch_scope_feeds_dropdowns(): void
    {
        $company = Company::factory()->create();
        $branchA = \App\Models\Branch::factory()->create(['company_id' => $company->id]);
        $branchB = \App\Models\Branch::factory()->create(['company_id' => $company->id]);

        $all = Gender::factory()->create(['company_id' => $company->id]);
        $onlyA = Gender::factory()->create(['company_id' => $company->id]);
        $onlyA->facilities()->sync([$branchA->id]);

        $forA = Gender::withoutCompanyScope(fn ($q) => $q->where('company_id', $company->id)->forBranch($branchA->id)->pluck('id'));
        $forB = Gender::withoutCompanyScope(fn ($q) => $q->where('company_id', $company->id)->forBranch($branchB->id)->pluck('id'));

        $this->assertEqualsCanonicalizing([$all->id, $onlyA->id], $forA->all());
        $this->assertEqualsCanonicalizing([$all->id], $forB->all());
    }
}
