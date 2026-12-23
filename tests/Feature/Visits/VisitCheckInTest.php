<?php

namespace Tests\Feature\Visits;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\QueueToken;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Specialty;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B3.1 — check-in desk: the single funnel (appointment-linked and
 *  walk-in both open a visit + triage token), the one-open-visit
 *  guard, idempotent double check-in, D-9 transitions, the
 *  appointment mirror, and scope negatives. */
class VisitCheckInTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B3.1'): Role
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

    /** One role holding permissions for several page keys — for flows
     *  that cross surfaces (B3.1 check-in + B2.3 booking actions). */
    protected function grantPages(User $user, array $matrix): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach ($matrix as $pageKey => $caps) {
            RolePermission::create(array_merge(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function doctor(User $user): DoctorProfile
    {
        $desig = Designation::factory()->create([
            'company_id' => $user->company_id, 'is_clinical' => true,
        ]);
        $staff = Staff::factory()->create([
            'company_id' => $user->company_id, 'designation_id' => $desig->id,
        ]);

        return DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'specialty_id' => Specialty::factory()->create(['company_id' => $user->company_id])->id,
            'clinic_id' => Clinic::factory()->create([
                'company_id' => $user->company_id,
                'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
            ])->id,
        ]);
    }

    protected function patient(User $user): Patient
    {
        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    /** A scheduled appointment today in the user's branch. */
    protected function todayAppointment(User $user): Appointment
    {
        return Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $this->patient($user)->id,
            'doctor_profile_id' => $this->doctor($user)->id,
            'clinic_id' => Clinic::factory()->create([
                'company_id' => $user->company_id,
                'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
            ])->id,
            'appointment_date' => now()->toDateString(),
            'start_time' => '08:00', 'end_time' => '08:30',
            'status' => 'scheduled',
        ]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/visits/check-in')->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $apt = $this->todayAppointment($user);
        $visit = Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $this->patient($user)->id,
        ]);

        $this->actingAs($user)->get('/visits/check-in')->assertForbidden();
        $this->actingAs($user)->get('/visits/check-in/search?q=ab')->assertForbidden();
        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}")->assertForbidden();
        $this->actingAs($user)->post('/visits/check-in/walk-in', [])->assertForbidden();
        $this->actingAs($user)->patch("/visits/{$visit->id}/cancel", ['reason' => 'x'])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B3.1']);
    }

    public function test_checking_in_a_booking_opens_visit_and_triage_token(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $apt = $this->todayAppointment($user);

        $this->actingAs($user)
            ->post("/visits/check-in/appointment/{$apt->id}")
            ->assertRedirect();

        $apt->refresh();
        $this->assertSame('checked_in', $apt->status);

        $visit = Visit::first();
        $this->assertSame('appointment', $visit->visit_type);
        $this->assertSame('waiting_triage', $visit->status);
        $this->assertSame($apt->id, $visit->appointment_id);
        $this->assertSame($apt->patient_id, $visit->patient_id);
        $this->assertSame($apt->doctor_profile_id, $visit->doctor_profile_id);
        $this->assertMatchesRegularExpression('/^VIS-\d{6}$/', $visit->visit_number);

        $token = $visit->currentToken('reception');
        $this->assertSame(1, $token->token_number);
        $this->assertSame('waiting', $token->status);
        $this->assertSame('Q-01', $token->label());

        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'B3.1']);
    }

    public function test_double_check_in_is_idempotent(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $apt = $this->todayAppointment($user);

        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}");
        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}")->assertRedirect();

        $this->assertSame(1, Visit::count());
        $this->assertSame(1, QueueToken::count());
    }

    public function test_walk_in_check_in_opens_visit_without_booking(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $patient = $this->patient($user);

        $this->actingAs($user)->post('/visits/check-in/walk-in', [
            'patient_id' => $patient->id,
            'visit_type' => 'emergency',
            'check_in_notes' => 'chest pain',
        ])->assertRedirect();

        $visit = Visit::first();
        $this->assertSame('emergency', $visit->visit_type);
        $this->assertNull($visit->appointment_id);
        $this->assertNull($visit->doctor_profile_id);
        $this->assertSame('chest pain', $visit->check_in_notes);
        $this->assertSame('waiting_triage', $visit->status);
        $this->assertSame(1, $visit->currentToken('reception')->token_number);
    }

    public function test_patient_cannot_hold_two_open_visits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $patient = $this->patient($user);
        Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'open_key' => $patient->id,
        ]);

        $this->actingAs($user)->post('/visits/check-in/walk-in', [
            'patient_id' => $patient->id, 'visit_type' => 'walk_in',
        ])
            ->assertSessionHasErrors(['patient_id']);

        $this->assertSame(1, Visit::count());
    }

    public function test_second_visit_allowed_once_first_closes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'void']);
        $patient = $this->patient($user);
        $first = Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'open_key' => $patient->id,
        ]);

        $this->actingAs($user)->patch("/visits/{$first->id}/cancel", ['reason' => 'mistake'])
            ->assertRedirect();

        $this->actingAs($user)->post('/visits/check-in/walk-in', [
            'patient_id' => $patient->id, 'visit_type' => 'walk_in',
        ])->assertRedirect();

        $this->assertSame(2, Visit::count());
    }

    public function test_cancelling_visit_releases_token_and_mirrors_booking(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'void']);
        $apt = $this->todayAppointment($user);

        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}");
        $visit = Visit::first();

        $this->actingAs($user)->patch("/visits/{$visit->id}/cancel", ['reason' => 'wrong patient'])
            ->assertRedirect();

        $visit->refresh();
        $this->assertSame('cancelled', $visit->status);
        $this->assertNull($visit->open_key);
        $this->assertSame('skipped', $visit->currentToken('reception')->status);

        // Mirror — the booking is released too.
        $this->assertSame('cancelled', $apt->fresh()->status);
    }

    public function test_cancelling_booking_closes_its_visit(): void
    {
        $user = $this->makeUser();
        $this->grantPages($user, ['B3.1' => ['view', 'create'], 'B2.3' => ['view', 'edit', 'void']]);
        $apt = $this->todayAppointment($user);

        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}");
        $visit = Visit::first();

        $this->actingAs($user)->patch("/appointments/{$apt->id}/cancel", ['reason' => 'patient left'])
            ->assertRedirect();

        $this->assertSame('cancelled', $visit->fresh()->status);
    }

    public function test_b24_walk_in_funnels_into_a_visit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'B2.4');
        $patient = $this->patient($user);
        $doctor = $this->doctor($user);

        $this->actingAs($user)->post('/appointments/walk-in', [
            'patient_id' => $patient->id,
            'doctor_profile_id' => $doctor->id,
            'reason' => 'fever',
        ])->assertRedirect();

        $apt = Appointment::first();
        $this->assertSame('checked_in', $apt->status);

        $visit = Visit::first();
        $this->assertSame($apt->id, $visit->appointment_id);
        $this->assertSame('waiting_triage', $visit->status);
        $this->assertSame('Q-01', $visit->currentToken('reception')->label());
    }

    public function test_b23_check_in_funnels_into_a_visit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit'], 'B2.3');
        $apt = $this->todayAppointment($user);

        $this->actingAs($user)->patch("/appointments/{$apt->id}/check-in")->assertRedirect();

        $visit = Visit::first();
        $this->assertSame($apt->id, $visit->appointment_id);
        $this->assertSame('checked_in', $apt->fresh()->status);
    }

    public function test_future_appointment_cannot_check_in(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $apt = $this->todayAppointment($user);
        $apt->forceFill(['appointment_date' => now()->addDay()->toDateString()])->save();

        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}")
            ->assertSessionHasErrors(['status']);

        $this->assertSame(0, Visit::count());
    }

    public function test_terminal_appointment_cannot_check_in(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $apt = $this->todayAppointment($user);
        $apt->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();

        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}")
            ->assertSessionHasErrors(['status']);

        $this->assertSame(0, Visit::count());
    }

    public function test_cross_branch_records_are_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'void']);

        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $apt = Appointment::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id,
            'appointment_date' => now()->toDateString(), 'status' => 'scheduled',
        ]);
        $visit = Visit::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id,
        ]);

        $this->actingAs($user)->post("/visits/check-in/appointment/{$apt->id}")->assertNotFound();
        $this->actingAs($user)->patch("/visits/{$visit->id}/cancel", ['reason' => 'x'])->assertNotFound();

        // Cross-branch patient can't be walked in either.
        $foreignPatient = Patient::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id,
        ]);
        $this->actingAs($user)->post('/visits/check-in/walk-in', [
            'patient_id' => $foreignPatient->id, 'visit_type' => 'walk_in',
        ])->assertSessionHasErrors(['patient_id']);
    }

    public function test_check_in_requires_reason_to_cancel(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        $visit = Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $this->patient($user)->id,
        ]);

        $this->actingAs($user)->patch("/visits/{$visit->id}/cancel", [])
            ->assertSessionHasErrors(['reason']);
    }

    public function test_tokens_number_per_day_and_reset(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        foreach (range(1, 3) as $i) {
            $this->actingAs($user)->post('/visits/check-in/walk-in', [
                'patient_id' => $this->patient($user)->id, 'visit_type' => 'walk_in',
            ]);
        }

        $this->assertSame([1, 2, 3], QueueToken::orderBy('id')->pluck('token_number')->all());
        $this->assertSame('Q-03', QueueToken::latest('id')->first()->label());
    }

    public function test_visit_status_transitions_are_enforced(): void
    {
        $user = $this->makeUser();
        $visit = Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $this->patient($user)->id,
        ]);

        $service = app(\App\Services\VisitService::class);

        // waiting_triage → completed is illegal (must flow through the queue).
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->transition($visit, 'completed', $user);
    }

    public function test_date_range_widens_expected_and_arrivals(): void
    {
        $user = $this->makeUser();
        $this->grant($user);

        $old = $this->todayAppointment($user);
        $old->forceFill(['appointment_date' => now()->subDays(3)->toDateString()])->save();

        Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $this->patient($user)->id,
            'arrived_at' => now()->subDays(2),
        ]);

        // Default — today only.
        $this->actingAs($user)->get('/visits/check-in')
            ->assertInertia(fn ($page) => $page
                ->component('Visits/CheckIn')
                ->has('expected', 0)
                ->has('arrivals', 0));

        // A picked window covers both lists — inverted range swaps.
        $this->actingAs($user)->get('/visits/check-in'
            .'?from='.now()->subDays(3)->toDateString()
            .'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('expected', 1)
                ->has('arrivals', 1)
                ->where('filters.from', now()->subDays(3)->toDateString())
                ->where('filters.to', now()->toDateString()));

        $this->actingAs($user)->get('/visits/check-in'
            .'?from='.now()->toDateString()
            .'&to='.now()->subDays(3)->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('expected', 1)
                ->has('arrivals', 1));
    }
}
