<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Specialty;
use App\Models\Staff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B2.3–B2.6 — lifecycle transitions (D-9), reschedule, cancel with
 *  reason, walk-in (B2.4), reminder queue (B2.5), no-show (B2.6),
 *  scope and audit. */
class AppointmentLifecycleTest extends TestCase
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

    protected function chain(User $user, ?int $dayOfWeek = null, array $schedule = []): array
    {
        $desig = Designation::factory()->create([
            'company_id' => $user->company_id, 'is_clinical' => true,
        ]);
        $staff = Staff::factory()->create([
            'company_id' => $user->company_id, 'designation_id' => $desig->id,
        ]);
        $doctor = DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'specialty_id' => Specialty::factory()->create(['company_id' => $user->company_id])->id,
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

    protected function appt(User $user, array $overrides = []): Appointment
    {
        return Appointment::factory()->create(array_merge([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ])->id,
            'doctor_profile_id' => DoctorProfile::factory()->create(['company_id' => $user->company_id])->id,
            'clinic_id' => Clinic::factory()->create(['company_id' => $user->company_id])->id,
            'appointment_date' => now()->toDateString(),
            'start_time' => '00:00', 'end_time' => '00:30',
            'slot_key' => 'k|'.$user->id.'|'.fake()->unique()->numberBetween(1, 99999),
        ], $overrides));
    }

    public function test_full_lifecycle_scheduled_to_completed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $a = $this->appt($user);

        $this->actingAs($user)->patch("/appointments/{$a->id}/check-in")->assertRedirect();
        $this->assertSame('checked_in', $a->fresh()->status);
        $this->assertNotNull($a->fresh()->checked_in_at);

        $this->actingAs($user)->patch("/appointments/{$a->id}/start-consult")->assertRedirect();
        $this->assertSame('in_consultation', $a->fresh()->status);

        $this->actingAs($user)->patch("/appointments/{$a->id}/complete")->assertRedirect();
        $this->assertSame('completed', $a->fresh()->status);
        $this->assertNotNull($a->fresh()->completed_at);

        // Terminal — nothing moves a completed appointment.
        $this->actingAs($user)->patch("/appointments/{$a->id}/check-in")
            ->assertSessionHasErrors('status');
    }

    public function test_illegal_transitions_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $a = $this->appt($user);

        // scheduled → completed skips the queue — refused (D-9).
        $this->actingAs($user)->patch("/appointments/{$a->id}/complete")
            ->assertSessionHasErrors('status');
        $this->assertSame('scheduled', $a->fresh()->status);
    }

    public function test_check_in_before_the_day_is_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $a = $this->appt($user, ['appointment_date' => now()->addDay()->toDateString()]);

        $this->actingAs($user)->patch("/appointments/{$a->id}/check-in")
            ->assertSessionHasErrors('status');
        $this->assertSame('scheduled', $a->fresh()->status);
    }

    public function test_cancel_releases_the_slot_and_keeps_the_record(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        [$doctor, , $sched] = $this->chain($user);
        $date = now()->addDay()->toDateString();

        $a = $this->appt($user, [
            'doctor_profile_id' => $doctor->id,
            'doctor_schedule_id' => $sched->id,
            'clinic_id' => $sched->clinic_id,
            'appointment_date' => $date,
            'start_time' => '09:00', 'end_time' => '09:30',
            'slot_key' => "{$doctor->id}|{$date}|09:00",
        ]);

        // No reason → validation fails.
        $this->actingAs($user)->patch("/appointments/{$a->id}/cancel", [])
            ->assertSessionHasErrors('reason');

        $this->actingAs($user)->patch("/appointments/{$a->id}/cancel", ['reason' => 'Patient called'])
            ->assertRedirect();

        $a->refresh();
        $this->assertSame('cancelled', $a->status);
        $this->assertNull($a->slot_key); // slot released for rebooking
        $this->assertSame('Patient called', $a->cancellation_reason);
        $this->assertSame($user->id, $a->cancelled_by);
        $this->assertNotNull($a->cancelled_at);
        $this->assertNull($a->deleted_at); // record kept, not deleted (D-7)

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'record_id' => $a->id, 'reason' => 'Patient called',
        ]);
    }

    public function test_cancelled_slot_is_bookable_again(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        [$doctor] = $this->chain($user, 1);
        $date = Carbon::parse('next monday')->toDateString();

        $this->appt($user, [
            'doctor_profile_id' => $doctor->id,
            'appointment_date' => $date,
            'start_time' => '10:00', 'end_time' => '10:30',
            'status' => 'cancelled', 'slot_key' => null,
        ]);

        $res = $this->actingAs($user)
            ->getJson("/appointments/slots?doctor_profile_id={$doctor->id}&date={$date}")
            ->json('slots');

        $this->assertTrue(collect($res)->firstWhere('start', '10:00')['available']);
    }

    public function test_no_show_requires_the_appointment_to_have_started(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit'], 'B2.6');
        $a = $this->appt($user, [
            'appointment_date' => now()->addDay()->toDateString(),
            'start_time' => '10:00', 'end_time' => '10:30',
        ]);

        // Tomorrow — hasn't happened yet.
        $this->actingAs($user)->patch("/appointments/{$a->id}/no-show")
            ->assertSessionHasErrors('status');

        $a->update(['appointment_date' => now()->toDateString(), 'start_time' => '00:01']);
        $this->actingAs($user)->patch("/appointments/{$a->id}/no-show")->assertRedirect();
        $this->assertSame('no_show', $a->fresh()->status);
        $this->assertNotNull($a->fresh()->no_show_at);
    }

    public function test_no_show_capability_is_separate_from_list_edit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']); // B2.3 — but no B2.6
        $a = $this->appt($user);

        $this->actingAs($user)->patch("/appointments/{$a->id}/no-show")->assertForbidden();
    }

    public function test_reschedule_moves_the_slot_and_revives_no_shows(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        [$doctor, , $sched] = $this->chain($user, 1);
        $oldDate = Carbon::parse('next monday')->toDateString();
        $newDate = Carbon::parse('next monday')->addWeek()->toDateString();

        $a = $this->appt($user, [
            'doctor_profile_id' => $doctor->id,
            'doctor_schedule_id' => $sched->id,
            'clinic_id' => $sched->clinic_id,
            'appointment_date' => $oldDate,
            'start_time' => '08:00', 'end_time' => '08:30',
            'status' => 'no_show', 'no_show_at' => now(), 'slot_key' => null,
        ]);

        $this->actingAs($user)->patch("/appointments/{$a->id}/reschedule", [
            'date' => $newDate, 'start_time' => '11:00',
        ])->assertRedirect();

        $a->refresh();
        $this->assertSame('scheduled', $a->status); // revived
        $this->assertSame($newDate, $a->appointment_date->toDateString());
        $this->assertSame('11:00', substr((string) $a->start_time, 0, 5));
        $this->assertSame('11:30', substr((string) $a->end_time, 0, 5));
        $this->assertSame(1, $a->reschedule_count);
        $this->assertNull($a->no_show_at);
        $this->assertSame("{$doctor->id}|{$newDate}|11:00", $a->slot_key);
    }

    public function test_reschedule_to_taken_slot_is_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        [$doctor] = $this->chain($user, 1);
        $date = Carbon::parse('next monday')->toDateString();

        $this->appt($user, [
            'doctor_profile_id' => $doctor->id,
            'appointment_date' => $date, 'start_time' => '09:00', 'end_time' => '09:30',
            'slot_key' => "{$doctor->id}|{$date}|09:00",
        ]);
        $mover = $this->appt($user, [
            'doctor_profile_id' => $doctor->id,
            'appointment_date' => $date, 'start_time' => '08:00', 'end_time' => '08:30',
            'slot_key' => "{$doctor->id}|{$date}|08:00",
        ]);

        $this->actingAs($user)->patch("/appointments/{$mover->id}/reschedule", [
            'date' => $date, 'start_time' => '09:00',
        ])->assertSessionHasErrors('start_time');
        $this->assertSame('08:00', substr((string) $mover->fresh()->start_time, 0, 5));
    }

    public function test_cross_branch_appointment_is_not_found(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $foreign = Appointment::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);

        // S-5: object-level check returns 404, never "exists".
        $this->actingAs($user)->patch("/appointments/{$foreign->id}/check-in")->assertNotFound();
        $this->actingAs($user)->patch("/appointments/{$foreign->id}/cancel", ['reason' => 'x'])->assertNotFound();
    }

    public function test_walk_in_checks_in_immediately(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.4');
        // Schedule covering right now → walk-in attaches to it.
        [$doctor, , $sched] = $this->chain($user, now()->dayOfWeek, [
            'start_time' => '00:00', 'end_time' => '23:59',
        ]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->post('/appointments/walk-in', [
            'patient_id' => $patient->id,
            'doctor_profile_id' => $doctor->id,
            'reason' => 'Fever',
        ])->assertRedirect();

        $a = Appointment::firstOrFail();
        $this->assertSame('checked_in', $a->status);
        $this->assertSame('walk_in', $a->source);
        $this->assertSame($sched->id, $a->doctor_schedule_id);
        $this->assertNull($a->slot_key); // queue entry, not a grid claim
        $this->assertNotNull($a->checked_in_at);
    }

    public function test_reminder_queue_is_idempotent(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.5');
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'phone' => '+254700000001',
        ]);
        $tomorrow = Carbon::tomorrow()->toDateString();
        $this->appt($user, [
            'patient_id' => $patient->id,
            'appointment_date' => $tomorrow,
        ]);
        // A cancelled appointment must NOT get a reminder.
        $this->appt($user, [
            'appointment_date' => $tomorrow, 'status' => 'cancelled', 'slot_key' => null,
        ]);

        $this->actingAs($user)->post('/appointments/reminders/generate')->assertRedirect();
        $this->assertSame(1, AppointmentReminder::count());
        $rem = AppointmentReminder::first();
        $this->assertSame('pending', $rem->status);
        $this->assertSame('+254700000001', $rem->phone);

        // Generating again creates nothing new (unique per send time).
        $this->actingAs($user)->post('/appointments/reminders/generate')->assertRedirect();
        $this->assertSame(1, AppointmentReminder::count());
    }

    public function test_no_show_report_lists_and_rates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view'], 'B2.6');
        $this->appt($user, ['status' => 'no_show', 'no_show_at' => now()]);
        $this->appt($user, ['status' => 'scheduled']);

        $this->actingAs($user)->get('/appointments/no-shows')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Appointments/NoShows')
                ->has('rows', 1)
                ->where('stats.this_month', 1));
    }
}
