<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\QualificationType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.9 — Qualification types: gating, level enum, CRUD + audit,
 *  soft-delete/restore, facilities pivot + forBranch feed. */
class QualificationTypeMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'password' => 'Str0ng!Passw0rd',
            'status' => 'active',
        ], $attrs));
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
            ['role_id' => $role->id, 'page_key' => 'A3.9'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'QT-MBBS',
            'name' => 'Bachelor of Medicine & Surgery',
            'description' => null,
            'level' => 'degree',
            'display_order' => 1,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/hr/qualification-types')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = QualificationType::factory()->create();

        $this->actingAs($user)->get('/hr/qualification-types')->assertForbidden();
        $this->actingAs($user)->post('/hr/qualification-types', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/hr/qualification-types/{$row->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/hr/qualification-types/{$row->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.9']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        QualificationType::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/hr/qualification-types')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/QualificationTypes'));
    }

    public function test_create_with_level_and_invalid_level_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/hr/qualification-types', $this->payload())
            ->assertSessionHasNoErrors();
        $row = QualificationType::where('code', 'QT-MBBS')->firstOrFail();
        $this->assertSame('degree', $row->level);
        $this->assertSame('Degree', $row->levelLabel());
        $this->assertSame($user->company_id, $row->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.9']);

        $this->actingAs($user)->post('/hr/qualification-types', $this->payload([
            'code' => 'QT-X', 'name' => 'X', 'level' => 'wizardry',
        ]))->assertSessionHasErrors('level');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $row = QualificationType::factory()->create([
            'company_id' => $user->company_id, 'level' => 'diploma',
        ]);

        $this->actingAs($user)->put("/hr/qualification-types/{$row->id}", $this->payload([
            'code' => $row->code, 'name' => $row->name, 'level' => 'masters',
        ]))->assertSessionHasNoErrors();

        $entry = AuditEntry::where('page_key', 'A3.9')->where('action', 'update')->latest('id')->firstOrFail();
        $this->assertSame('diploma', $entry->old_values['level']);
        $this->assertSame('masters', $entry->new_values['level']);
    }

    public function test_status_soft_delete_restore_and_facilities(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit', 'void']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/hr/qualification-types', $this->payload([
            'facility_ids' => [$branch->id],
        ]))->assertSessionHasNoErrors();
        $row = QualificationType::where('code', 'QT-MBBS')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $row->facilities->pluck('id')->all());

        QualificationType::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, QualificationType::forBranch($branch->id)->get());
        $this->assertCount(1, QualificationType::forBranch($other->id)->get());

        $this->actingAs($user)->patch("/hr/qualification-types/{$row->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/hr/qualification-types/{$row->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('qualification_types', ['id' => $row->id]);

        $this->actingAs($user)->patch("/hr/qualification-types/{$row->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->deleted_at);
    }
}
