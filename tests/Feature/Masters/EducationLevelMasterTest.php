<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\EducationLevel;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.7 — Education level master: gating, rank rule, CRUD + audit,
 *  CSV export and validated import. */
class EducationLevelMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.7'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'phd',
            'name' => 'Doctorate',
            'rank' => 60,
            'description' => 'Test level',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/education-levels')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = EducationLevel::factory()->create();

        $this->actingAs($user)->get('/masters/education-levels')->assertForbidden();
        $this->actingAs($user)->post('/masters/education-levels', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/education-levels/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/education-levels/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/education-levels/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/education-levels-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/education-levels-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.7']);
    }

    public function test_create_requires_rank_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/education-levels', $this->payload(['rank' => null]))
            ->assertSessionHasErrors('rank');

        $this->actingAs($user)
            ->post('/masters/education-levels', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.education-levels'));

        $row = EducationLevel::where('code', 'phd')->firstOrFail();
        $this->assertSame(60, $row->rank);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.7', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = EducationLevel::factory()->create(['name' => 'Before', 'rank' => 5, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/education-levels/{$row->id}", $this->payload(['name' => 'After', 'rank' => 55]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.7')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertSame(5, $entry->old_values['rank']);
        $this->assertSame(55, $entry->new_values['rank']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = EducationLevel::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/education-levels/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/education-levels/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/education-levels/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_rank(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        $response = $this->actingAs($user)->get('/masters/education-levels-export');
        $response->assertOk();
        $this->assertStringContainsString('rank', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.7']);

        $commit = $this->actingAs($user)->post('/masters/education-levels-import', [
            'file' => UploadedFile::fake()->createWithContent('e.csv', "code,name,rank\nim1,Vocational,25\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $this->assertDatabaseHas('education_levels', ['code' => 'im1', 'rank' => 25]);
    }
}
