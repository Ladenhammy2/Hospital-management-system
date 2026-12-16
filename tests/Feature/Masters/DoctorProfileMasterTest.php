<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DoctorProfile;
use App\Models\ProfessionalCouncil;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.4 — Doctor profiles: gating, clinical-staff rule, specialty/sub
 *  consistency, council + reg no., clinic/room coherence, one profile
 *  per staff, audit + delete guards + feeds. */
class DoctorProfileMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A3.4'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function clinicalStaff(User $user): Staff
    {
        $desig = Designation::factory()->create([
            'company_id' => $user->company_id, 'is_clinical' => true,
        ]);

        return Staff::factory()->create([
            'company_id' => $user->company_id, 'designation_id' => $desig->id,
        ]);
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'DOC-001',
            'name' => 'Dr. Test',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'staff_id' => null,
            'specialty_id' => null,
            'sub_specialty_id' => null,
            'council_id' => null,
            'registration_number' => 'REG-1001',
            'consultation_fee' => 1500,
            'clinic_id' => null,
            'room_id' => null,
            'can_order' => true,
            'can_prescribe' => true,
            'has_admitting_rights' => false,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/doctors/profiles')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = DoctorProfile::factory()->create();

        $this->actingAs($user)->get('/doctors/profiles')->assertForbidden();
        $this->actingAs($user)->post('/doctors/profiles', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/doctors/profiles/{$row->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/doctors/profiles/{$row->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.4']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        DoctorProfile::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/doctors/profiles')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/DoctorProfiles'));
    }

    public function test_create_full_profile(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $staff = $this->clinicalStaff($user);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);
        $sub = Specialty::factory()->sub()->create([
            'company_id' => $user->company_id, 'parent_id' => $spec->id,
        ]);
        $council = ProfessionalCouncil::factory()->create(['company_id' => $user->company_id]);
        $clinic = Clinic::factory()->create([
            'company_id' => $user->company_id,
            'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $room = Room::factory()->create([
            'company_id' => $user->company_id, 'clinic_id' => $clinic->id,
        ]);

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id, 'specialty_id' => $spec->id,
            'sub_specialty_id' => $sub->id, 'council_id' => $council->id,
            'clinic_id' => $clinic->id, 'room_id' => $room->id,
        ]))->assertSessionHasNoErrors();

        $row = DoctorProfile::where('code', 'DOC-001')->firstOrFail();
        $this->assertSame($staff->id, $row->staff_id);
        $this->assertSame($sub->id, $row->sub_specialty_id);
        $this->assertSame('1500.00', $row->consultation_fee);
        $this->assertTrue($row->can_order);
        $this->assertFalse($row->has_admitting_rights);
        $this->assertSame($user->company_id, $row->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.4']);
    }

    public function test_non_clinical_staff_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $desig = Designation::factory()->create([
            'company_id' => $user->company_id, 'is_clinical' => false,
        ]);
        $staff = Staff::factory()->create([
            'company_id' => $user->company_id, 'designation_id' => $desig->id,
        ]);

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id,
            'specialty_id' => Specialty::factory()->create(['company_id' => $user->company_id])->id,
        ]))->assertSessionHasErrors('staff_id');
    }

    public function test_one_profile_per_staff_and_unique_reg_number(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $staff = $this->clinicalStaff($user);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);
        $existing = DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'registration_number' => 'REG-EXISTS',
        ]);

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id, 'specialty_id' => $spec->id,
        ]))->assertSessionHasErrors('staff_id');

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $this->clinicalStaff($user)->id, 'specialty_id' => $spec->id,
            'registration_number' => 'REG-EXISTS',
        ]))->assertSessionHasErrors('registration_number');
    }

    public function test_sub_specialty_must_belong_to_specialty(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $staff = $this->clinicalStaff($user);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);
        $otherParent = Specialty::factory()->create(['company_id' => $user->company_id]);
        $subUnderOther = Specialty::factory()->sub()->create([
            'company_id' => $user->company_id, 'parent_id' => $otherParent->id,
        ]);
        $topLevel = Specialty::factory()->create(['company_id' => $user->company_id]);

        // Sub under a different parent → rejected.
        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id, 'specialty_id' => $spec->id,
            'sub_specialty_id' => $subUnderOther->id,
        ]))->assertSessionHasErrors('sub_specialty_id');

        // A top-level row in the sub field → rejected.
        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id, 'specialty_id' => $spec->id,
            'sub_specialty_id' => $topLevel->id,
        ]))->assertSessionHasErrors('sub_specialty_id');

        // A sub-specialty in the primary field → rejected.
        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id, 'specialty_id' => $subUnderOther->id,
        ]))->assertSessionHasErrors('specialty_id');
    }

    public function test_room_must_belong_to_clinic(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $staff = $this->clinicalStaff($user);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);
        $dept = Department::factory()->create(['company_id' => $user->company_id]);
        $clinicA = Clinic::factory()->create(['company_id' => $user->company_id, 'department_id' => $dept->id]);
        $clinicB = Clinic::factory()->create(['company_id' => $user->company_id, 'department_id' => $dept->id]);
        $roomB = Room::factory()->create(['company_id' => $user->company_id, 'clinic_id' => $clinicB->id]);

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id, 'specialty_id' => $spec->id,
            'clinic_id' => $clinicA->id, 'room_id' => $roomB->id,
        ]))->assertSessionHasErrors('room_id');
    }

    public function test_cross_tenant_fks_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $staff = $this->clinicalStaff($user);

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id,
            'specialty_id' => Specialty::factory()->create()->id,
        ]))->assertSessionHasErrors('specialty_id');

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => Staff::factory()->create()->id,
            'specialty_id' => Specialty::factory()->create(['company_id' => $user->company_id])->id,
        ]))->assertSessionHasErrors('staff_id');

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id,
            'specialty_id' => Specialty::factory()->create(['company_id' => $user->company_id])->id,
            'council_id' => ProfessionalCouncil::factory()->create()->id,
        ]))->assertSessionHasErrors('council_id');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $staff = $this->clinicalStaff($user);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);
        $row = DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'specialty_id' => $spec->id, 'consultation_fee' => 1000,
        ]);

        $this->actingAs($user)->put("/doctors/profiles/{$row->id}", $this->payload([
            'code' => $row->code, 'name' => $row->name,
            'staff_id' => $row->staff_id, 'specialty_id' => $row->specialty_id,
            'registration_number' => $row->registration_number,
            'consultation_fee' => 2000,
        ]))->assertSessionHasNoErrors();

        $entry = AuditEntry::where('page_key', 'A3.4')->where('action', 'update')->latest('id')->firstOrFail();
        $this->assertSame('1000.00', $entry->old_values['consultation_fee']);
        $this->assertSame('2000.00', $entry->new_values['consultation_fee']);
        $this->assertSame($row->staff->name, $entry->new_values['staff']);
    }

    public function test_status_soft_delete_restore_and_facilities(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit', 'void']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $staff = $this->clinicalStaff($user);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/doctors/profiles', $this->payload([
            'staff_id' => $staff->id, 'specialty_id' => $spec->id,
            'facility_ids' => [$branch->id],
        ]))->assertSessionHasNoErrors();
        $row = DoctorProfile::where('code', 'DOC-001')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $row->facilities->pluck('id')->all());

        $this->actingAs($user)->patch("/doctors/profiles/{$row->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/doctors/profiles/{$row->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('doctor_profiles', ['id' => $row->id]);

        $this->actingAs($user)->patch("/doctors/profiles/{$row->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->deleted_at);
    }

    /** D-7 the other way: staff with a profile cannot be deleted. */
    public function test_staff_with_profile_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit', 'void']);
        RolePermission::create([
            'role_id' => $user->primary_role_id, 'page_key' => 'A3.1',
            'can_view' => true, 'can_create' => false, 'can_edit' => false,
            'can_void' => true, 'can_approve' => false, 'can_export' => false,
        ]);

        $staff = $this->clinicalStaff($user);
        DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
        ]);

        $this->actingAs($user)->delete("/hr/staff/{$staff->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNull($staff->fresh()->deleted_at);
    }
}
