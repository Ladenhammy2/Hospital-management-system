<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use App\Models\Holiday;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Specialty;
use App\Models\Staff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B2.1 + B2.3 — slot engine, booking rules, double-book guard,
 *  holiday handling, scoped patient/doctor validation. */
class AppointmentBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        return $user;
    }

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B2.3'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    /** A bookable chain in the user's company/branch: clinical staff →
     *  doctor profile, clinic, and a schedule covering [$day] of week. */
    protected function chain(User $user, ?int $dayOfWeek = null, array $schedule = []): array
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
            'specialty_id' => $spec->id, 'consultation_fee' => 1500,
        ]);
        $clinic = Clinic::factory()->create([
            'company_id' => $user->company_id,
            'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $sched = DoctorSchedule::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'doctor_profile_id' => $doctor->id,
            'day_of_week' => $dayOfWeek ?? now()->addDay()->dayOfWeek,
            'start_time' => '08:00', 'end_time' => '14:00',
            'slot_length_minutes' => 30,
            'clinic_id' => $clinic->id,
            'skip_holidays' => true,
        ], $schedule));

        return [$doctor, $clinic, $sched];
    }

    protected function patient(User $user): Patient
    {
        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/appointments')->assertRedirect('/login');
        $this->get('/appointments/book')->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->get('/appointments')->assertForbidden();
        $this->actingAs($user)->get('/appointments/book')->assertForbidden();
        $this->actingAs($user)->post('/appointments/book', [])->assertForbidden();
        $this->actingAs($user)->get('/appointments/calendar')->assertForbidden();
        $this->actingAs($user)->get('/appointments/walk-in')->assertForbidden();
        $this->actingAs($user)->post('/appointments/walk-in', [])->assertForbidden();
        $this->actingAs($user)->get('/appointments/reminders')->assertForbidden();
        $this->actingAs($user)->get('/appointments/no-shows')->assertForbidden();
        $this->actingAs($user)->get('/appointments/slots?doctor_profile_id=1&date=2027-01-04')->assertForbidden();
        $this->actingAs($user)->patch("/appointments/{$row->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($user)->patch("/appointments/{$row->id}/check-in")->assertForbidden();
        $this->actingAs($user)->patch("/appointments/{$row->id}/no-show")->assertForbidden();
        $this->actingAs($user)->patch("/appointments/{$row->id}/reschedule", ['date' => '2027-01-05', 'start_time' => '08:00'])->assertForbidden();

        foreach (['B2.1', 'B2.2', 'B2.3', 'B2.4', 'B2.5', 'B2.6'] as $key) {
            $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => $key]);
        }
    }

    public function test_index_lists_only_this_branch_and_date(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $date = now()->toDateString();

        $mine = Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $this->patient($user)->id,
            'doctor_profile_id' => DoctorProfile::factory()->create(['company_id' => $user->company_id])->id,
            'clinic_id' => Clinic::factory()->create(['company_id' => $user->company_id])->id,
            'appointment_date' => $date,
        ]);
        // Another day + another branch — both invisible.
        Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'appointment_date' => now()->addWeek()->toDateString(),
        ]);
        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $otherBranch->id,
            'appointment_date' => $date,
        ]);

        $this->actingAs($user)->get('/appointments')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Appointments/Index')
                ->has('rows', 1)
                ->where('rows.0.appointment_number', $mine->appointment_number));
    }

    public function test_slots_feed_reflects_schedule_and_bookings(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        [$doctor, , $sched] = $this->chain($user, 1); // Mondays
        $date = Carbon::parse('next monday')->toDateString();

        // An existing booking blocks its slot.
        Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'doctor_profile_id' => $doctor->id,
            'doctor_schedule_id' => $sched->id,
            'clinic_id' => $sched->clinic_id,
            'appointment_date' => $date, 'start_time' => '08:00', 'end_time' => '08:30',
            'status' => 'scheduled',
        ]);

        $res = $this->actingAs($user)
            ->getJson("/appointments/slots?doctor_profile_id={$doctor->id}&date={$date}")
            ->assertOk()->json();

        $this->assertCount(12, $res['slots']); // 6h ÷ 30m
        $this->assertFalse($res['slots'][0]['available']); // 08:00 taken
        $this->assertTrue($res['slots'][1]['available']);
        $this->assertFalse($res['holiday']);
    }

    public function test_booking_creates_numbered_appointment_with_fee_snapshot(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.1');
        [$doctor] = $this->chain($user);
        $patient = $this->patient($user);
        $date = now()->addDay()->toDateString();

        $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $patient->id,
            'doctor_profile_id' => $doctor->id,
            'date' => $date,
            'start_time' => '09:00',
            'source' => 'reception',
            'reason' => 'Fever review',
        ])->assertRedirect();

        $a = Appointment::firstOrFail();
        $this->assertSame('scheduled', $a->status);
        $this->assertStringStartsWith('APT-', $a->appointment_number);
        $this->assertSame('09:30', substr((string) $a->end_time, 0, 5));
        $this->assertSame('1500.00', $a->consultation_fee); // D-8 snapshot
        $this->assertSame($user->id, $a->booked_by);
        $this->assertNotNull($a->slot_key);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'record_type' => Appointment::class, 'page_key' => 'B2.1',
        ]);
    }

    public function test_double_booking_same_slot_is_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.1');
        [$doctor] = $this->chain($user);
        $patient = $this->patient($user);
        $date = now()->addDay()->toDateString();

        $post = fn () => $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $patient->id,
            'doctor_profile_id' => $doctor->id,
            'date' => $date,
            'start_time' => '10:00',
            'source' => 'reception',
        ]);

        $post()->assertRedirect();
        $post()->assertSessionHasErrors('start_time');
        $this->assertSame(1, Appointment::count());
    }

    public function test_booking_off_grid_time_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.1');
        [$doctor] = $this->chain($user);

        $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $this->patient($user)->id,
            'doctor_profile_id' => $doctor->id,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '09:17', // not on the 30-min grid
            'source' => 'reception',
        ])->assertSessionHasErrors('start_time');
    }

    public function test_holiday_blocks_skip_holidays_schedules(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.1');
        [$doctor] = $this->chain($user);
        $date = now()->addDay();

        Holiday::factory()->create([
            'company_id' => $user->company_id, 'date' => $date->toDateString(),
        ]);

        $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $this->patient($user)->id,
            'doctor_profile_id' => $doctor->id,
            'date' => $date->toDateString(),
            'start_time' => '08:00',
            'source' => 'reception',
        ])->assertSessionHasErrors('start_time');
        $this->assertSame(0, Appointment::count());
    }

    public function test_holiday_ignores_schedules_that_do_not_skip(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.1');
        [$doctor] = $this->chain($user, null, ['skip_holidays' => false]);
        $date = now()->addDay();

        Holiday::factory()->create([
            'company_id' => $user->company_id, 'date' => $date->toDateString(),
        ]);

        $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $this->patient($user)->id,
            'doctor_profile_id' => $doctor->id,
            'date' => $date->toDateString(),
            'start_time' => '08:00',
            'source' => 'reception',
        ])->assertRedirect();
        $this->assertSame(1, Appointment::count());
    }

    public function test_past_date_and_bad_references_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.1');
        [$doctor] = $this->chain($user);

        // Yesterday
        $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $this->patient($user)->id,
            'doctor_profile_id' => $doctor->id,
            'date' => now()->subDay()->toDateString(),
            'start_time' => '08:00',
            'source' => 'reception',
        ])->assertSessionHasErrors('date');

        // Patient at another branch (S-7: cannot book outside own scope)
        $otherBranchPatient = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $otherBranchPatient->id,
            'doctor_profile_id' => $doctor->id,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'source' => 'reception',
        ])->assertSessionHasErrors('patient_id');

        // Doctor profile in another company
        $foreign = DoctorProfile::factory()->create();
        $this->actingAs($user)->post('/appointments/book', [
            'patient_id' => $this->patient($user)->id,
            'doctor_profile_id' => $foreign->id,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'source' => 'reception',
        ])->assertSessionHasErrors('doctor_profile_id');
    }

    public function test_room_conflict_blocks_the_slot(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $room = \App\Models\Room::factory()->create(['company_id' => $user->company_id]);

        [$doctorA, , $schedA] = $this->chain($user, 1, ['room_id' => $room->id]);
        [$doctorB] = $this->chain($user, 1, ['room_id' => $room->id]);
        $date = Carbon::parse('next monday')->toDateString();

        Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'doctor_profile_id' => $doctorA->id, 'room_id' => $room->id,
            'appointment_date' => $date, 'start_time' => '09:00', 'end_time' => '09:30',
            'status' => 'scheduled',
        ]);

        $res = $this->actingAs($user)
            ->getJson("/appointments/slots?doctor_profile_id={$doctorB->id}&date={$date}")
            ->assertOk()->json();

        $slot = collect($res['slots'])->firstWhere('start', '09:00');
        $this->assertFalse($slot['available']); // room taken by doctor A
    }

    public function test_patient_search_is_scoped_and_minimal(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view'], 'B2.1');
        $mine = $this->patient($user);
        $otherBranchPatient = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);

        $res = $this->actingAs($user)
            ->getJson('/appointments/book/search?q='.substr($mine->mrn, 0, 6))
            ->assertOk()->json('rows');

        $ids = collect($res)->pluck('id');
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($otherBranchPatient->id)); // S-13 facility scope
    }
}
