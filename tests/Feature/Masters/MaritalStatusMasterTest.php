<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\MaritalStatus;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.3 — Marital status master (common fields only): gating, CRUD +
 *  audit, deactivate-vs-delete, CSV export and validated import. */
class MaritalStatusMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.3'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'coh',
            'name' => 'Cohabiting',
            'description' => 'Test status',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/marital-status')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = MaritalStatus::factory()->create();

        $this->actingAs($user)->get('/masters/marital-status')->assertForbidden();
        $this->actingAs($user)->post('/masters/marital-status', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/marital-status/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/marital-status/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/marital-status/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/marital-status-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/marital-status-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.3']);
    }

    public function test_index_lists_seeded_and_created_rows(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        MaritalStatus::factory()->create(['name' => 'Betrothed', 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/marital-status');
        $response->assertOk();

        $names = collect($response->viewData('page')['props']['rows'])->pluck('name');
        $this->assertContains('Betrothed', $names);
    }

    public function test_create_validates_rules_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        MaritalStatus::factory()->create(['code' => 'taken', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/marital-status', $this->payload(['code' => 'taken']))
            ->assertSessionHasErrors('code');

        $this->actingAs($user)
            ->post('/masters/marital-status', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.marital-status'));

        $row = MaritalStatus::where('code', 'coh')->firstOrFail();
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.3', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = MaritalStatus::factory()->create(['name' => 'Before', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/marital-status/{$row->id}", $this->payload(['name' => 'After']))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.3')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = MaritalStatus::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/marital-status/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/marital-status/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/marital-status/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        $response = $this->actingAs($user)->get('/masters/marital-status-export');
        $response->assertOk();
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.3']);

        $commit = $this->actingAs($user)->post('/masters/marital-status-import', [
            'file' => UploadedFile::fake()->createWithContent('m.csv', "code,name\nim1,Civil union\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $this->assertDatabaseHas('marital_statuses', ['code' => 'im1', 'name' => 'Civil union']);
    }
}
