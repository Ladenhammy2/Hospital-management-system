<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Gender;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.7 — Leave type master: gating, CRUD + audit, entitlement/rule
 *  fields, gender restriction (company-scoped), facilities pivot. */
class LeaveTypeMasterTest extends TestCase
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
            'code' => 'LT-MAT',
            'name' => 'Maternity Leave',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'is_paid' => true,
            'annual_entitlement_days' => 90,
            'max_consecutive_days' => 90,
            'allow_carry_forward' => false,
            'requires_approval' => true,
            'requires_document' => true,
            'gender_id' => null,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/hr/leave-types')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $lt = LeaveType::factory()->create();

        $this->actingAs($user)->get('/hr/leave-types')->assertForbidden();
        $this->actingAs($user)->post('/hr/leave-types', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/hr/leave-types/{$lt->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/hr/leave-types/{$lt->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.7']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view']);
        LeaveType::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/hr/leave-types')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/LeaveTypes'));
    }

    public function test_create_with_all_rule_fields(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view', 'create']);

        $female = Gender::factory()->create([
            'company_id' => $user->company_id, 'code' => 'F', 'name' => 'Female',
        ]);

        $this->actingAs($user)
            ->post('/hr/leave-types', $this->payload(['gender_id' => $female->id]))
            ->assertSessionHasNoErrors();

        $lt = LeaveType::where('code', 'LT-MAT')->firstOrFail();
        $this->assertTrue($lt->is_paid);
        $this->assertSame(90, $lt->annual_entitlement_days);
        $this->assertSame(90, $lt->max_consecutive_days);
        $this->assertTrue($lt->requires_approval);
        $this->assertTrue($lt->requires_document);
        $this->assertFalse($lt->allow_carry_forward);
        $this->assertSame($female->id, $lt->gender_id);
        $this->assertSame($user->company_id, $lt->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.7']);
    }

    public function test_cross_tenant_gender_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view', 'create']);

        $foreign = Gender::factory()->create(); // other company

        $this->actingAs($user)
            ->post('/hr/leave-types', $this->payload(['gender_id' => $foreign->id]))
            ->assertSessionHasErrors('gender_id');
    }

    public function test_entitlement_bounds_are_enforced(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/leave-types', $this->payload(['annual_entitlement_days' => 400]))
            ->assertSessionHasErrors('annual_entitlement_days');

        $this->actingAs($user)
            ->post('/hr/leave-types', $this->payload(['max_consecutive_days' => -1]))
            ->assertSessionHasErrors('max_consecutive_days');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view', 'edit']);
        $lt = LeaveType::factory()->create([
            'company_id' => $user->company_id, 'is_paid' => true,
        ]);

        $this->actingAs($user)
            ->put("/hr/leave-types/{$lt->id}", $this->payload([
                'code' => $lt->code, 'name' => $lt->name,
                'is_paid' => false, 'requires_document' => true,
            ]))
            ->assertSessionHasNoErrors();

        $lt->refresh();
        $this->assertFalse($lt->is_paid);

        $entry = AuditEntry::where('page_key', 'A3.7')->where('action', 'update')
            ->latest('id')->firstOrFail();
        $this->assertTrue((bool) $entry->old_values['is_paid']);
        $this->assertFalse((bool) $entry->new_values['is_paid']);
    }

    public function test_cross_tenant_record_cannot_be_updated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view', 'edit']);
        $foreign = LeaveType::factory()->create(); // other company

        $this->actingAs($user)
            ->put("/hr/leave-types/{$foreign->id}", $this->payload())
            ->assertNotFound();
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view', 'edit', 'void']);
        $lt = LeaveType::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/hr/leave-types/{$lt->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($lt->fresh()->active);

        $this->actingAs($user)->delete("/hr/leave-types/{$lt->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('leave_types', ['id' => $lt->id]);

        $this->actingAs($user)->patch("/hr/leave-types/{$lt->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($lt->fresh()->deleted_at);
    }

    public function test_facilities_pivot_syncs_and_forbranch_narrows_feed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.7', ['view', 'create']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/leave-types', $this->payload(['facility_ids' => [$branch->id]]))
            ->assertSessionHasNoErrors();

        $lt = LeaveType::where('code', 'LT-MAT')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $lt->facilities->pluck('id')->all());

        LeaveType::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, LeaveType::forBranch($branch->id)->get());
        $this->assertCount(1, LeaveType::forBranch($other->id)->get());
    }
}
