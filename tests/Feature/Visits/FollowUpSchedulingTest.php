<?php

namespace Tests\Feature\Visits;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use App\Models\FollowUp;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.12 — follow-up scheduling: recommend a review on the encounter
 *  (D-2) → optionally slot it into a real B2.x appointment (source
 *  consult) → cancel reverses both layers. */
class FollowUpSchedulingTest extends TestCase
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

    protected function grant(User $user, array $grants): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach ($grants as $pageKey => $caps) {
            RolePermission::create(array_merge(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function consulting(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'test complaint', $user);

        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        return $visit->fresh();
    }

    protected function followUpOn(Visit $visit, User $user, array $data = []): FollowUp
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups", array_merge([
            'review_date' => now()->addDays(14)->toDateString(),
            'interval_days' => 14,
            'reason' => 'Wound check',
        ], $data))->assertRedirect();

        return FollowUp::latest('id')->first();
    }

    /** A doctor with a covering schedule on the given date's weekday. */
    protected function bookableDoctor(User $user, Carbon $date): DoctorProfile
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $doctor = DoctorProfile::factory()->create(['company_id' => $user->company_id]);
        $clinic = Clinic::factory()->create(['company_id' => $user->company_id]);
        DoctorSchedule::factory()->create([
            'company_id' => $user->company_id,
            'doctor_profile_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'day_of_week' => $date->dayOfWeek,
            'start_time' => '08:00', 'end_time' => '14:00',
            'slot_length_minutes' => 30,
        ]);

        return $doctor;
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $fu = FollowUp::factory()->create([
            'patient_id' => $visit->patient_id, 'visit_id' => $visit->id,
            'encounter_id' => $visit->currentEncounter()->id,
        ]);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups", [
            'review_date' => $date->toDateString(), 'reason' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->get("/follow-ups/slots?doctor_profile_id={$doctor->id}&date={$date->toDateString()}")
            ->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", [
            'doctor_profile_id' => $doctor->id, 'date' => $date->toDateString(), 'start_time' => '08:00',
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/cancel", [
            'reason' => 'x',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.12']);
    }

    public function test_recommend_anchors_on_the_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create']]);
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $date = now()->addDays(14)->toDateString();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups", [
            'review_date' => $date,
            'interval_days' => 14,
            'reason' => 'Wound check + dressing review',
            'instructions' => 'Bring the dressing kit; keep wound dry.',
        ])->assertRedirect();

        $f = FollowUp::sole();
        $this->assertSame('planned', $f->status);
        $this->assertSame($visit->id, $f->visit_id);
        $this->assertSame($visit->currentEncounter()->id, $f->encounter_id);   // D-2
        $this->assertSame($visit->patient_id, $f->patient_id);
        $this->assertSame($user->id, $f->created_by);                          // C-9
        $this->assertStringStartsWith('FUP-', $f->fol_number);                 // D-10
        $this->assertSame(14, $f->interval_days);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.12',
            'record_type' => FollowUp::class,
        ]);
    }

    public function test_past_dates_and_empty_reason_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups", [
            'review_date' => now()->subDay()->toDateString(), 'reason' => 'x',
        ])->assertSessionHasErrors('review_date');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups", [
            'review_date' => now()->addDays(3)->toDateString(),
        ])->assertSessionHasErrors('reason');
    }

    public function test_book_creates_a_real_consult_sourced_appointment(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create', 'edit'], 'B2.1' => ['view', 'create']]);
        $visit = $this->consulting($user);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);
        $fu = $this->followUpOn($visit, $user, ['review_date' => $date->toDateString()]);

        $probe = app(\App\Services\AppointmentService::class)
            ->slotsFor($doctor, $date, $user->branch_id)
            ->firstWhere('start', '09:00');
        $resp = $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", [
            'doctor_profile_id' => $doctor->id,
            'date' => $date->toDateString(),
            'start_time' => '09:00',
        ]);
        $resp->assertSessionHasNoErrors()->assertRedirect();

        $fu->refresh();
        $this->assertSame('booked', $fu->status);
        $this->assertSame($doctor->id, $fu->doctor_profile_id);

        $appt = $fu->appointment;
        $this->assertNotNull($appt);
        $this->assertSame('consult', $appt->source);                  // B5.12 lineage
        $this->assertSame('scheduled', $appt->status);
        $this->assertSame($visit->patient_id, $appt->patient_id);
        $this->assertSame('09:00', substr($appt->start_time, 0, 5));
        $this->assertNotNull($appt->slot_key);                        // real slot claim
        $this->assertStringStartsWith('APT-', $appt->appointment_number);
    }

    public function test_booking_a_planned_follow_up_works_after_the_encounter_closes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit'], 'B5.12' => ['create', 'edit'], 'B2.1' => ['view', 'create']]);
        $visit = $this->consulting($user);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);
        $fu = $this->followUpOn($visit, $user, ['review_date' => $date->toDateString()]);

        // Doctor finishes — the encounter closes; the plan is still
        // next week's work, so booking must not freeze with the chart.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/finish")->assertRedirect();
        $this->assertNotNull($visit->fresh()->currentEncounter()?->ended_at
            ?? $visit->fresh()->encounters()->latest('id')->first()->ended_at);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", [
            'doctor_profile_id' => $doctor->id,
            'date' => $date->toDateString(),
            'start_time' => '09:00',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('booked', $fu->fresh()->status);
    }

    public function test_book_into_an_uncovered_time_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);
        $fu = $this->followUpOn($visit, $user);

        // 22:00 — no session covers it.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", [
            'doctor_profile_id' => $doctor->id,
            'date' => $date->toDateString(),
            'start_time' => '22:00',
        ])->assertSessionHasErrors('start_time');

        $this->assertSame('planned', $fu->fresh()->status);
        $this->assertNull($fu->fresh()->appointment_id);
    }

    public function test_a_taken_slot_cannot_be_double_booked(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);
        $fu = $this->followUpOn($visit, $user);
        $fu2 = $this->followUpOn($visit, $user, ['reason' => 'Second review']);

        $payload = ['doctor_profile_id' => $doctor->id, 'date' => $date->toDateString(), 'start_time' => '10:00'];
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", $payload)
            ->assertRedirect();
        $this->assertSame('booked', $fu->fresh()->status);

        // Same doctor+date+start → the slot engine refuses.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu2->id}/book", $payload)
            ->assertSessionHasErrors('start_time');
        $this->assertSame('planned', $fu2->fresh()->status);
    }

    public function test_cancel_booked_releases_the_appointment_too(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);
        $fu = $this->followUpOn($visit, $user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", [
            'doctor_profile_id' => $doctor->id, 'date' => $date->toDateString(), 'start_time' => '09:00',
        ]);
        $apptId = $fu->fresh()->appointment_id;

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/cancel", [
            'reason' => 'Patient travelling — will rebook next month',
        ])->assertRedirect();

        $fu->refresh();
        $this->assertSame('cancelled', $fu->status);
        $this->assertSame($user->id, $fu->cancelled_by);

        $appt = Appointment::find($apptId);
        $this->assertSame('cancelled', $appt->status);      // the slot released too
        $this->assertNull($appt->slot_key);
        $this->assertSame($user->id, $appt->cancelled_by);

        // Terminal — can't rebook or re-cancel (D-9).
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", [
            'doctor_profile_id' => $doctor->id, 'date' => $date->toDateString(), 'start_time' => '11:00',
        ])->assertSessionHasErrors();
    }

    public function test_done_derives_from_the_linked_appointment(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create', 'edit', 'view'], 'B5.2' => ['view']]);
        $visit = $this->consulting($user);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);
        $fu = $this->followUpOn($visit, $user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$fu->id}/book", [
            'doctor_profile_id' => $doctor->id, 'date' => $date->toDateString(), 'start_time' => '09:00',
        ]);

        // Chart still shows `booked`.
        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.follow_ups.0.status', 'booked')
                ->where('encounter.follow_ups.0.appointment_number', fn ($n) => str_starts_with($n, 'APT-')));

        // Linked appointment completes → the card reads `done`.
        $fu->fresh()->appointment->update(['status' => 'completed', 'completed_at' => now()]);
        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page->where('encounter.follow_ups.0.status', 'done'));
    }

    public function test_closed_encounter_blocks_new_recommendations(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create']]);
        $visit = $this->consulting($user);
        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups", [
            'review_date' => now()->addDays(7)->toDateString(), 'reason' => 'x',
        ])->assertSessionHasErrors('follow_up');
    }

    public function test_off_visit_and_cross_branch_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);
        $foreign = $this->followUpOn($otherVisit, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups/{$foreign->id}/cancel", [
            'reason' => 'x',
        ])->assertNotFound();

        // Cross-branch: another branch's plan is invisible even on its own visit URL.
        $other = $this->makeUser();
        $this->grant($other, ['B5.12' => ['create']]);
        $branchVisit = $this->consulting($other);
        $branchFu = $this->followUpOn($branchVisit, $other);

        $this->actingAs($user)->post("/visits/{$branchVisit->id}/consult/follow-ups/{$branchFu->id}/cancel", [
            'reason' => 'x',
        ])->assertNotFound();
    }

    public function test_foreign_company_doctor_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['create']]);
        $visit = $this->consulting($user);

        $foreign = DoctorProfile::factory()->create(['company_id' => Company::factory()->create()->id]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/follow-ups", [
            'review_date' => now()->addDays(7)->toDateString(),
            'reason' => 'x', 'doctor_profile_id' => $foreign->id,
        ])->assertSessionHasErrors('doctor_profile_id');
    }

    public function test_slots_feed_returns_covering_sessions(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.12' => ['view']]);
        $date = now()->addDays(14);
        $doctor = $this->bookableDoctor($user, $date);

        $this->actingAs($user)
            ->get("/follow-ups/slots?doctor_profile_id={$doctor->id}&date={$date->toDateString()}")
            ->assertOk()
            ->assertJsonStructure(['holiday', 'slots'])
            ->assertJsonPath('holiday', false);

        // U-2 — every feed hit is a recorded read.
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B5.12',
        ]);
    }
}
