<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Occupation;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.6 — Occupation master: gating, CRUD + audit, occupation_group,
 *  deactivate-vs-delete, CSV export and validated import. */
class OccupationMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.6'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'nur',
            'name' => 'Nurse',
            'occupation_group' => 'Health worker',
            'description' => 'Test occupation',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/occupations')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = Occupation::factory()->create();

        $this->actingAs($user)->get('/masters/occupations')->assertForbidden();
        $this->actingAs($user)->post('/masters/occupations', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/occupations/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/occupations/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/occupations/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/occupations-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/occupations-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.6']);
    }

    public function test_index_lists_rows_with_group_label(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        Occupation::factory()->create(['name' => 'Midwife', 'occupation_group' => 'Health worker', 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/occupations');
        $response->assertOk();

        $row = collect($response->viewData('page')['props']['rows'])->firstWhere('name', 'Midwife');
        $this->assertSame('Health worker', $row['occupation_group']);
    }

    public function test_create_validates_rules_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        Occupation::factory()->create(['code' => 'taken', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/occupations', $this->payload(['code' => 'taken']))
            ->assertSessionHasErrors('code');

        $this->actingAs($user)
            ->post('/masters/occupations', $this->payload(['occupation_group' => str_repeat('x', 101)]))
            ->assertSessionHasErrors('occupation_group');

        $this->actingAs($user)
            ->post('/masters/occupations', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.occupations'));

        $row = Occupation::where('code', 'nur')->firstOrFail();
        $this->assertSame('Health worker', $row->occupation_group);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.6', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = Occupation::factory()->create(['name' => 'Before', 'occupation_group' => 'Old group', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/occupations/{$row->id}", $this->payload(['name' => 'After', 'occupation_group' => 'New group']))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.6')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertSame('Old group', $entry->old_values['occupation_group']);
        $this->assertSame('New group', $entry->new_values['occupation_group']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = Occupation::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/occupations/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/occupations/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/occupations/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_group_column(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        $response = $this->actingAs($user)->get('/masters/occupations-export');
        $response->assertOk();
        $this->assertStringContainsString('occupation_group', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.6']);

        $commit = $this->actingAs($user)->post('/masters/occupations-import', [
            'file' => UploadedFile::fake()->createWithContent('o.csv',
                "code,name,occupation_group\nim1,Midwife,Health worker\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $this->assertDatabaseHas('occupations', [
            'code' => 'im1', 'name' => 'Midwife', 'occupation_group' => 'Health worker',
        ]);
    }
}
