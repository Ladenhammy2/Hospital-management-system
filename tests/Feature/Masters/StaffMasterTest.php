<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Gender;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.1 — Staff/employee register: gating, CRUD + audit, designation/
 *  department/user links, unique code & id_number, non-unique names,
 *  head-of-department delete guard, facilities pivot. */
class StaffMasterTest extends TestCase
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
            'code' => 'EMP-001',
            'name' => 'Jane Mwangi',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'employment_type' => 'permanent',
            'employment_status' => 'active',
            'date_joined' => '2024-01-15',
            'phone' => '+254700000001',
            'email' => 'jane@clinic.test',
            'id_number' => 'ID-7788',
            'license_no' => 'KMPDC-1234',
            'gender_id' => null,
            'department_id' => null,
            'user_id' => null,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/hr/staff')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $s = Staff::factory()->create();

        $this->actingAs($user)->get('/hr/staff')->assertForbidden();
        $this->actingAs($user)->post('/hr/staff', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/hr/staff/{$s->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/hr/staff/{$s->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.1']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view']);
        Staff::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/hr/staff')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/Staff'));
    }

    public function test_create_with_full_employment_record(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'create']);

        $designation = Designation::factory()->create([
            'company_id' => $user->company_id, 'is_clinical' => true,
        ]);
        $department = Department::factory()->create(['company_id' => $user->company_id]);
        $gender = Gender::factory()->create(['company_id' => $user->company_id]);
        $linked = User::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id,
                'department_id' => $department->id,
                'gender_id' => $gender->id,
                'user_id' => $linked->id,
            ]))
            ->assertSessionHasNoErrors();

        $s = Staff::where('code', 'EMP-001')->firstOrFail();
        $this->assertSame($designation->id, $s->designation_id);
        $this->assertSame($department->id, $s->department_id);
        $this->assertSame($gender->id, $s->gender_id);
        $this->assertSame($linked->id, $s->user_id);
        $this->assertSame('permanent', $s->employment_type);
        $this->assertSame('2024-01-15', $s->date_joined->toDateString());
        $this->assertTrue($s->isClinical());
        $this->assertSame($user->company_id, $s->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.1']);
    }

    public function test_cross_tenant_designation_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'create']);

        $foreign = Designation::factory()->create(); // other company

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload(['designation_id' => $foreign->id]))
            ->assertSessionHasErrors('designation_id');
    }

    public function test_names_may_repeat_but_code_and_id_number_are_unique(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'create']);
        $designation = Designation::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload(['designation_id' => $designation->id]))
            ->assertSessionHasNoErrors();

        // Same name, different code + id_number → allowed (people share names).
        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id,
                'code' => 'EMP-002', 'id_number' => 'ID-9999',
            ]))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Staff::where('name', 'Jane Mwangi')->count());

        // Duplicate code → rejected; duplicate id_number → rejected.
        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id, 'id_number' => 'ID-1111',
            ]))
            ->assertSessionHasErrors('code');
        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id, 'code' => 'EMP-003',
            ]))
            ->assertSessionHasErrors('id_number');
    }

    public function test_one_user_links_one_staff_record(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'create']);
        $designation = Designation::factory()->create(['company_id' => $user->company_id]);
        $linked = User::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id, 'user_id' => $linked->id,
            ]))
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id,
                'code' => 'EMP-002', 'id_number' => 'ID-2',
                'user_id' => $linked->id,
            ]))
            ->assertSessionHasErrors('user_id');
    }

    public function test_invalid_employment_fields_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'create']);
        $designation = Designation::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id, 'employment_type' => 'boss',
            ]))
            ->assertSessionHasErrors('employment_type');

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id, 'employment_status' => 'retired',
            ]))
            ->assertSessionHasErrors('employment_status');
    }

    public function test_delete_refused_while_heading_a_department(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'void']);
        $s = Staff::factory()->create(['company_id' => $user->company_id]);
        Department::factory()->create([
            'company_id' => $user->company_id, 'head_staff_id' => $s->id,
        ]);

        $this->actingAs($user)->delete("/hr/staff/{$s->id}")
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.1']);

        Department::where('head_staff_id', $s->id)->update(['head_staff_id' => null]);
        $this->actingAs($user)->delete("/hr/staff/{$s->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('staff', ['id' => $s->id]);
    }

    public function test_staff_count_blocks_department_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.1', ['view', 'void']);
        $dept = Department::factory()->create(['company_id' => $user->company_id]);
        Staff::factory()->create([
            'company_id' => $user->company_id, 'department_id' => $dept->id,
        ]);

        $this->actingAs($user)->delete("/masters/departments/{$dept->id}")
            ->assertSessionHasErrors('delete');
    }

    public function test_cross_tenant_record_cannot_be_updated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'edit']);
        $foreign = Staff::factory()->create();

        $this->actingAs($user)
            ->put("/hr/staff/{$foreign->id}", $this->payload())
            ->assertNotFound();
    }

    public function test_facilities_pivot_syncs_and_forbranch_narrows_feed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.1', ['view', 'create']);
        $designation = Designation::factory()->create(['company_id' => $user->company_id]);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/staff', $this->payload([
                'designation_id' => $designation->id,
                'facility_ids' => [$branch->id],
            ]))
            ->assertSessionHasNoErrors();

        $s = Staff::where('code', 'EMP-001')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $s->facilities->pluck('id')->all());

        Staff::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, Staff::forBranch($branch->id)->get());
        $this->assertCount(1, Staff::forBranch($other->id)->get());
    }
}
