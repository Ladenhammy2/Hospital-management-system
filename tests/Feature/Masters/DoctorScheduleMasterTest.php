<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Room;
use App\Models\ShiftDefinition;
use App\Models\Specialty;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.5 — Doctor schedules: gating, shift-vs-custom window, overlap
 *  guard, clinic/room coherence, validity ranges, delete guards. */
class DoctorScheduleMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'password' => 'Str0ng!Passw0rd',
            'status' => 'active',
        ], $attrs));
    }

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'A3.5'): Role
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);

        $role = Role::where('company_id', $company->id)->first()
            ?? tap(new Role, fn (Role $r) => $r->forceFill([
                'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
                'data_scope' => 'facility', 'company_id' => $company->id,
            ])->save());

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    /** A bookable chain in the user's company: clinical staff → profile,
     *  clinic (under a department), optional room. */
    protected function chain(User $user): array
    {
        $desig = Designation::factory()->create([
            'company_id' => $user->company_id, 'is_clinical' => true,
        ]);
        $staff = Staff::factory()->create([
            'company_id' => $user->company_id, 'designation_id' => $desig->id,
        ]);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);
        $doctor = DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'specialty_id' => $spec->id,
        ]);
        $clinic = Clinic::factory()->create([
            'company_id' => $user->company_id,
            'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
        ]);

        return [$doctor, $clinic];
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'SCH-MON-AM',
            'name' => null,
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'doctor_profile_id' => null,
            'day_of_week' => 1,
            'shift_definition_id' => null,
            'start_time' => '08:00',
            'end_time' => '14:00',
            'slot_length_minutes' => 30,
            'clinic_id' => null,
            'room_id' => null,
            'valid_from' => null,
            'valid_to' => null,
            'skip_holidays' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/doctors/schedules')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = DoctorSchedule::factory()->create();

        $this->actingAs($user)->get('/doctors/schedules')->assertForbidden();
        $this->actingAs($user)->post('/doctors/schedules', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/doctors/schedules/{$row->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/doctors/schedules/{$row->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.5']);
    }

    // ---------- multi-day create (days[] → one row per day) ----------

    public function test_multi_day_create_makes_one_row_per_day(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'code' => '', 'day_of_week' => null, 'days' => [1, 3, 5],
        ]))->assertRedirect();

        $rows = DoctorSchedule::orderBy('day_of_week')->get();
        $this->assertSame([1, 3, 5], $rows->pluck('day_of_week')->all());
        $this->assertSame(['DS0001', 'DS0002', 'DS0003'], $rows->pluck('code')->all());
        // Each row derived its own day-aware label.
        $this->assertStringContainsString('Mon', $rows[0]->name);
        $this->assertStringContainsString('Fri', $rows[2]->name);
        $this->assertDatabaseCount('doctor_schedules', 3);
    }

    public function test_every_day_creates_all_seven_rows(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'code' => '', 'day_of_week' => null, 'days' => [0, 1, 2, 3, 4, 5, 6],
        ]))->assertRedirect();

        $this->assertDatabaseCount('doctor_schedules', 7);
    }

    public function test_multi_day_create_suffixes_a_typed_code(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'code' => 'SCH-AM', 'day_of_week' => null, 'days' => [1, 3],
        ]))->assertRedirect();

        $this->assertSame(['SCH-AM-D1', 'SCH-AM-D3'],
            DoctorSchedule::orderBy('day_of_week')->pluck('code')->all());
    }

    public function test_multi_day_create_rolls_back_when_one_day_overlaps(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);
        // An existing Wednesday 08:00–14:00 block for the same doctor.
        DoctorSchedule::factory()->create([
            'company_id' => $user->company_id,
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'day_of_week' => 3, 'start_time' => '08:00', 'end_time' => '14:00',
        ]);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'day_of_week' => null, 'days' => [1, 3, 5], // Wednesday clashes
        ]))->assertSessionHasErrors('days');

        // All-or-nothing — only the pre-existing row survives.
        $this->assertDatabaseCount('doctor_schedules', 1);
    }

    public function test_multi_day_create_dedupes_repeated_days(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'code' => '', 'day_of_week' => null, 'days' => [2, 2, 4],
        ]))->assertRedirect();

        $this->assertSame([2, 4],
            DoctorSchedule::orderBy('day_of_week')->pluck('day_of_week')->all());
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        DoctorSchedule::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/doctors/schedules')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/DoctorSchedules'));
    }

    public function test_create_custom_window_derives_label_and_slots(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
        ]))->assertSessionHasNoErrors();

        $row = DoctorSchedule::where('code', 'SCH-MON-AM')->firstOrFail();
        // Name auto-derived: "Dr. … · Mon 08:00 – 14:00 @ …"
        $this->assertStringContainsString('Mon', $row->name);
        $this->assertStringContainsString('08:00', $row->name);
        $this->assertSame(12, $row->slotsCount()); // 6h / 30m
        $this->assertFalse($row->isOvernight());
        $this->assertSame('Ongoing', $row->effectiveLabel());
        $this->assertSame($user->company_id, $row->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.5']);
    }

    public function test_shift_supplies_times_and_nuls_explicit_ones(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);
        $shift = ShiftDefinition::factory()->create([
            'company_id' => $user->company_id, 'start_time' => '22:00', 'end_time' => '06:00',
        ]);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'shift_definition_id' => $shift->id,
            'start_time' => '08:00', 'end_time' => '09:00', // ignored — shift wins
        ]))->assertSessionHasNoErrors();

        $row = DoctorSchedule::where('code', 'SCH-MON-AM')->firstOrFail();
        $this->assertNull($row->start_time);
        $this->assertNull($row->end_time);
        $this->assertSame(22 * 60, $row->startMinutes());
        $this->assertSame(6 * 60 + 1440, $row->endMinutes()); // wraps midnight
        $this->assertTrue($row->isOvernight());
        $this->assertSame(16, $row->slotsCount()); // 8h / 30m
    }

    public function test_custom_times_required_without_shift(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'start_time' => null, 'end_time' => null,
        ]))->assertSessionHasErrors(['start_time', 'end_time']);

        // Same start/end is a zero-length window — rejected.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'start_time' => '08:00', 'end_time' => '08:00',
        ]))->assertSessionHasErrors('end_time');
    }

    public function test_overlap_guard_same_day_same_doctor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'valid_from' => '2027-01-01', 'valid_to' => '2027-01-31',
        ]))->assertSessionHasNoErrors(); // Mon 08:00–14:00, January only

        // Overlapping window → refused.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'code' => 'SCH-X1', 'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'start_time' => '12:00', 'end_time' => '16:00',
        ]))->assertSessionHasErrors('doctor_profile_id');

        // Different day → allowed.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'code' => 'SCH-X2', 'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'day_of_week' => 2, 'start_time' => '12:00', 'end_time' => '16:00',
        ]))->assertSessionHasNoErrors();

        // Adjacent (touching, not overlapping) → allowed.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'code' => 'SCH-X3', 'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'start_time' => '14:00', 'end_time' => '18:00',
        ]))->assertSessionHasNoErrors();

        // Overlapping time but disjoint validity window → allowed.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'code' => 'SCH-X4', 'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'start_time' => '10:00', 'end_time' => '12:00',
            'valid_from' => '2027-06-01', 'valid_to' => '2027-06-30',
        ]))->assertSessionHasNoErrors();

        // …but a validity window intersecting the base row's → refused.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'code' => 'SCH-X5', 'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'start_time' => '10:00', 'end_time' => '12:00',
            'valid_from' => '2027-01-15', 'valid_to' => '2027-02-15',
        ]))->assertSessionHasErrors('doctor_profile_id');
    }

    public function test_room_must_belong_to_clinic_and_fks_are_scoped(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        [$doctor, $clinic] = $this->chain($user);
        $otherClinic = Clinic::factory()->create([
            'company_id' => $user->company_id,
            'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $roomB = Room::factory()->create(['company_id' => $user->company_id, 'clinic_id' => $otherClinic->id]);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id, 'room_id' => $roomB->id,
        ]))->assertSessionHasErrors('room_id');

        // Cross-tenant doctor/clinic/shift rejected.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => DoctorProfile::factory()->create()->id,
            'clinic_id' => $clinic->id,
        ]))->assertSessionHasErrors('doctor_profile_id');

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => Clinic::factory()->create()->id,
        ]))->assertSessionHasErrors('clinic_id');

        // valid_to before valid_from → rejected.
        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'valid_from' => '2027-02-01', 'valid_to' => '2027-01-01',
        ]))->assertSessionHasErrors('valid_to');
    }

    public function test_update_writes_old_new_audit_and_ignores_self_overlap(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        [$doctor, $clinic] = $this->chain($user);
        $row = DoctorSchedule::factory()->create([
            'company_id' => $user->company_id, 'doctor_profile_id' => $doctor->id,
            'clinic_id' => $clinic->id, 'day_of_week' => 1,
            'start_time' => '08:00', 'end_time' => '14:00',
        ]);

        // Same window, same row → no overlap with itself.
        $this->actingAs($user)->put("/doctors/schedules/{$row->id}", $this->payload([
            'code' => $row->code, 'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'slot_length_minutes' => 20,
        ]))->assertSessionHasNoErrors();

        $entry = AuditEntry::where('page_key', 'A3.5')->where('action', 'update')->latest('id')->firstOrFail();
        $this->assertSame(30, $entry->old_values['slot_length_minutes']);
        $this->assertSame(20, $entry->new_values['slot_length_minutes']);
    }

    public function test_d7_guards_both_directions(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'void']);
        $this->grant($user, ['view', 'void'], 'A3.4');
        $this->grant($user, ['view', 'void'], 'A3.6');
        [$doctor, $clinic] = $this->chain($user);
        $shift = ShiftDefinition::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
        ]))->assertSessionHasNoErrors();

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'code' => 'SCH-SH', 'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'day_of_week' => 3, 'shift_definition_id' => $shift->id,
            'start_time' => null, 'end_time' => null,
        ]))->assertSessionHasNoErrors();

        // A profile with schedules → deactivate, not delete.
        $this->actingAs($user)->delete("/doctors/profiles/{$doctor->id}")
            ->assertSessionHasErrors('delete');

        // A shift cited by a schedule → deactivate, not delete.
        $this->actingAs($user)->delete("/hr/shift-definitions/{$shift->id}")
            ->assertSessionHasErrors('delete');
    }

    public function test_status_soft_delete_restore_and_facilities(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit', 'void']);
        [$doctor, $clinic] = $this->chain($user);
        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/doctors/schedules', $this->payload([
            'doctor_profile_id' => $doctor->id, 'clinic_id' => $clinic->id,
            'facility_ids' => [$branch->id],
        ]))->assertSessionHasNoErrors();
        $row = DoctorSchedule::where('code', 'SCH-MON-AM')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $row->facilities->pluck('id')->all());

        DoctorSchedule::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, DoctorSchedule::forBranch($branch->id)->get());
        $this->assertCount(1, DoctorSchedule::forBranch($other->id)->get());

        $this->actingAs($user)->patch("/doctors/schedules/{$row->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/doctors/schedules/{$row->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('doctor_schedules', ['id' => $row->id]);

        $this->actingAs($user)->patch("/doctors/schedules/{$row->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->deleted_at);
    }
}
