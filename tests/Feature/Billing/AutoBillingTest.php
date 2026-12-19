<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B9.2 — registration & consultation auto-billing. ONE service item
 *  per company carries each `billing_trigger` (A9.1); the armed item
 *  posts a `billing_tag`-stamped line onto the visit's invoice inside
 *  the check-in/consult transaction. The tag dedupes (a visit is
 *  billed once per event); unarmed = silent no-op. */
class AutoBillingTest extends TestCase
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

    protected function tenant(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
    }

    protected function armed(User $user, string $trigger, float $price = 100): ServiceItem
    {
        $this->tenant($user);
        \Illuminate\Support\Facades\Auth::login($user);
        $item = ServiceItem::create([
            'code' => 'F'.fake()->unique()->numberBetween(100, 9999),
            'name' => ucfirst($trigger).' fee', 'active' => true,
            'display_order' => 0, 'billing_trigger' => $trigger,
        ]);
        if ($price > 0) {
            ServiceItemPrice::create([
                'service_item_id' => $item->id, 'price' => $price,
                'effective_from' => today()->subDay(), 'status' => 'approved',
                'approved_by' => $user->id, 'approved_at' => now(),
            ]);
        }

        return $item;
    }

    protected function checkIn(User $user): Visit
    {
        $this->tenant($user);

        return app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);
    }

    /** Registration trigger fires inside check-in: the visit invoice
     *  appears with the tagged line at the tariff price. */
    public function test_registration_trigger_bills_at_check_in(): void
    {
        $user = $this->makeUser();
        $item = $this->armed($user, 'registration', 100);

        $visit = $this->checkIn($user);

        $invoice = Invoice::where('visit_id', $visit->id)->sole();
        $line = $invoice->items()->sole();
        $this->assertEquals($item->id, $line->service_item_id);
        $this->assertEquals('registration', $line->billing_tag);
        $this->assertEquals(100.0, (float) $line->total);
        $this->assertEquals('unpaid', $invoice->status);
        $this->assertEquals('visit', $invoice->source_type);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'module' => 'billing', 'page_key' => 'B9.2',
        ]);
    }

    /** Consult trigger fires at consultation start — and lands on the
     *  SAME visit invoice as the registration fee. */
    public function test_consult_trigger_bills_on_the_visit_invoice(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'registration', 100);
        $consultItem = $this->armed($user, 'consult', 250);

        $visit = $this->checkIn($user);
        $this->openConsult($visit, $user);

        $invoice = Invoice::where('visit_id', $visit->id)->sole();
        $this->assertEquals(2, $invoice->items()->count());
        $consult = $invoice->items()->where('billing_tag', 'consult')->sole();
        $this->assertEquals($consultItem->id, $consult->service_item_id);
        $this->assertEquals(250.0, (float) $consult->total);
        $this->assertEquals(350.0, (float) $invoice->fresh()->total);
    }

    /** A re-fired event is a no-op — the tag dedupes (F-5 shape). */
    public function test_repeated_trigger_posts_once(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'registration', 100);
        $visit = $this->checkIn($user);

        $charges = app(\App\Services\ChargeService::class);
        $this->assertNull($charges->postAutoCharge($visit->fresh(), 'registration', $user));

        $this->assertEquals(1, Invoice::where('visit_id', $visit->id)->first()->items()->count());
    }

    /** Nothing armed → the hook is a silent no-op; no invoice appears. */
    public function test_unarmed_trigger_is_silent(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkIn($user);

        $this->assertEquals(0, Invoice::where('visit_id', $visit->id)->count());
    }

    /** Category tariff wins over the generic fallback (F-2). */
    public function test_patient_category_tariff_prices_the_line(): void
    {
        $user = $this->makeUser();
        $this->tenant($user);
        \Illuminate\Support\Facades\Auth::login($user);
        $item = ServiceItem::create([
            'code' => 'REG', 'name' => 'Registration fee', 'active' => true,
            'display_order' => 0, 'billing_trigger' => 'registration',
        ]);
        ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 100,
            'effective_from' => today()->subDay(), 'status' => 'approved',
            'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $category = \App\Models\PatientCategory::factory()->create(['company_id' => $user->company_id]);
        ServiceItemPrice::create([
            'service_item_id' => $item->id, 'patient_category_id' => $category->id,
            'price' => 60, 'effective_from' => today()->subDay(), 'status' => 'approved',
            'approved_by' => $user->id, 'approved_at' => now(),
        ]);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_category_id' => $category->id,
        ]);
        $visit = app(VisitService::class)->checkInWalkIn($patient, null, 'walk_in', null, $user);

        $line = Invoice::where('visit_id', $visit->id)->sole()->items()->sole();
        $this->assertEquals(60.0, (float) $line->unit_price);
    }

    // ---------- per-doctor consult fee (B9.2 — doctor fee wins) ----------

    /** Drive a visit through the desk → triage → consult start. */
    protected function openConsult(Visit $visit, User $user): void
    {
        $service = app(VisitService::class);
        $service->call($visit->currentToken('reception'), $user); // desk announces → triage token
        $t = $visit->fresh()->currentToken('triage');
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);
    }

    protected function doctor(User $user, ?float $fee): \App\Models\DoctorProfile
    {
        $this->tenant($user);

        return \App\Models\DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'consultation_fee' => $fee,
        ]);
    }

    /** The encounter doctor's own fee prices the consult line — the
     *  armed item still names the charge; the tariff is ignored. */
    public function test_consult_bills_the_doctors_own_fee(): void
    {
        $user = $this->makeUser();
        $consultItem = $this->armed($user, 'consult', 250);
        $doctor = $this->doctor($user, 500);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $visit = app(VisitService::class)->checkInWalkIn($patient, $doctor, 'walk_in', null, $user);
        $this->openConsult($visit, $user);

        $consult = Invoice::where('visit_id', $visit->id)->sole()
            ->items()->where('billing_tag', 'consult')->sole();
        $this->assertEquals(500.0, (float) $consult->total);
        $this->assertEquals($consultItem->id, $consult->service_item_id);
        $this->assertEquals(0, (int) $consult->price_unresolved);
        $this->assertStringContainsString($doctor->name, $consult->description);
    }

    /** Doctor fee null → the armed item's tariff prices the line. */
    public function test_null_doctor_fee_falls_back_to_the_tariff(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'consult', 250);
        $doctor = $this->doctor($user, null);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $visit = app(VisitService::class)->checkInWalkIn($patient, $doctor, 'walk_in', null, $user);
        $this->openConsult($visit, $user);

        $consult = Invoice::where('visit_id', $visit->id)->sole()
            ->items()->where('billing_tag', 'consult')->sole();
        $this->assertEquals(250.0, (float) $consult->total);
        $this->assertEquals(0, (int) $consult->price_unresolved);
    }

    /** Neither doctor fee nor tariff → 0.00 flagged price_unresolved. */
    public function test_consult_with_no_fee_and_no_tariff_posts_unresolved(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'consult', 0); // armed, no price row
        $doctor = $this->doctor($user, null);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $visit = app(VisitService::class)->checkInWalkIn($patient, $doctor, 'walk_in', null, $user);
        $this->openConsult($visit, $user);

        $consult = Invoice::where('visit_id', $visit->id)->sole()
            ->items()->where('billing_tag', 'consult')->sole();
        $this->assertEquals(0.0, (float) $consult->total);
        $this->assertEquals(1, (int) $consult->price_unresolved);
    }

    /** D-8 — the fee booked on the appointment wins even after the
     *  doctor's profile fee changed since. */
    public function test_booked_fee_snapshot_wins_over_an_edited_profile_fee(): void
    {
        $user = $this->makeUser();
        $consultItem = $this->armed($user, 'consult', 250);
        $doctor = $this->doctor($user, 500); // fee raised to 500 after booking
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $appt = \App\Models\Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'doctor_profile_id' => $doctor->id,
            'consultation_fee' => 300, // the agreed fee at booking
        ]);
        $visit = Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'doctor_profile_id' => $doctor->id,
            'appointment_id' => $appt->id, 'visit_type' => 'appointment',
        ]);

        $item = app(\App\Services\ChargeService::class)
            ->postAutoCharge($visit, 'consult', $user, $doctor);

        $this->assertEquals(300.0, (float) $item->total);
        $this->assertEquals($consultItem->id, $item->service_item_id);
    }

    /** A covering doctor (not the booked one) bills his own live fee —
     *  he provides the service. */
    public function test_a_covering_doctor_bills_his_own_live_fee(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'consult', 250);
        $booked = $this->doctor($user, 400);
        $covering = \App\Models\DoctorProfile::factory()->create([
            'company_id' => $user->company_id, 'consultation_fee' => 700]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $appt = \App\Models\Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'doctor_profile_id' => $booked->id,
            'consultation_fee' => 400,
        ]);
        $visit = Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'doctor_profile_id' => $covering->id,
            'appointment_id' => $appt->id, 'visit_type' => 'appointment',
        ]);

        $item = app(\App\Services\ChargeService::class)
            ->postAutoCharge($visit, 'consult', $user, $covering);

        $this->assertEquals(700.0, (float) $item->total);
    }

    /** The doctor argument only applies to 'consult' — a registration
     *  charge still prices from the tariff. */
    public function test_registration_trigger_ignores_the_doctor_argument(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'registration', 100);
        $doctor = $this->doctor($user, 500);
        $visit = Visit::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ])->id,
        ]);

        $item = app(\App\Services\ChargeService::class)
            ->postAutoCharge($visit, 'registration', $user, $doctor);

        $this->assertEquals(100.0, (float) $item->total);
    }

    // ---------- consult_checkin — the pay-before-doctor consult fee ----------

    /** The armed consult_checkin item bills the visit doctor's own fee
     *  at CHECK-IN — before any consultation is opened. */
    public function test_consult_checkin_bills_the_doctors_fee_at_checkin(): void
    {
        $user = $this->makeUser();
        $consultItem = $this->armed($user, 'consult_checkin', 250);
        $doctor = $this->doctor($user, 500);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $visit = app(VisitService::class)->checkInWalkIn($patient, $doctor, 'walk_in', null, $user);

        $line = Invoice::where('visit_id', $visit->id)->sole()
            ->items()->where('billing_tag', 'consult_checkin')->sole();
        $this->assertEquals(500.0, (float) $line->total);
        $this->assertEquals($consultItem->id, $line->service_item_id);
        $this->assertEquals(0, (int) $line->price_unresolved);
        $this->assertStringContainsString($doctor->name, $line->description);
        // Billed before triage — the visit is still waiting.
        $this->assertEquals('waiting_triage', $visit->fresh()->status);
    }

    /** An appointment check-in bills the BOOKED snapshot at check-in
     *  (D-8) even though the profile fee rose since booking. */
    public function test_consult_checkin_bills_the_booked_snapshot(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'consult_checkin', 250);
        $doctor = $this->doctor($user, 500); // raised after booking
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $appt = \App\Models\Appointment::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $patient->id, 'doctor_profile_id' => $doctor->id,
            'consultation_fee' => 300, 'status' => 'scheduled',
            'appointment_date' => today()->toDateString(),
        ]);

        $visit = app(VisitService::class)->checkInFromAppointment($appt, $user);

        $line = Invoice::where('visit_id', $visit->id)->sole()
            ->items()->where('billing_tag', 'consult_checkin')->sole();
        $this->assertEquals(300.0, (float) $line->total);
    }

    /** Doctor without a fee → tariff; no doctor at all → tariff. */
    public function test_consult_checkin_falls_back_to_the_tariff(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'consult_checkin', 250);
        $doctor = $this->doctor($user, null);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $visit = app(VisitService::class)->checkInWalkIn($patient, $doctor, 'walk_in', null, $user);
        $this->assertEquals(250.0, (float) Invoice::where('visit_id', $visit->id)->sole()
            ->items()->where('billing_tag', 'consult_checkin')->sole()->total);

        $walkinNoDoctor = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);
        $this->assertEquals(250.0, (float) Invoice::where('visit_id', $walkinNoDoctor->id)->sole()
            ->items()->where('billing_tag', 'consult_checkin')->sole()->total);
    }

    /** Registration fee and check-in consult fee coexist — two armed
     *  items, two tagged lines on the one visit invoice. */
    public function test_consult_checkin_coexists_with_a_registration_fee(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'registration', 100);
        $this->armed($user, 'consult_checkin', 250);
        $doctor = $this->doctor($user, 500);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $visit = app(VisitService::class)->checkInWalkIn($patient, $doctor, 'walk_in', null, $user);

        $invoice = Invoice::where('visit_id', $visit->id)->sole();
        $this->assertEquals(100.0, (float) $invoice->items()->where('billing_tag', 'registration')->sole()->total);
        $this->assertEquals(500.0, (float) $invoice->items()->where('billing_tag', 'consult_checkin')->sole()->total);
        $this->assertEquals(600.0, (float) $invoice->fresh()->total);
    }

    // ---------- pay-before-triage gate (B9.2) ----------

    protected function heldVisit(User $user, float $doctorFee = 500, float $tariff = 250): Visit
    {
        $this->armed($user, 'consult_checkin', $tariff);
        $doctor = $this->doctor($user, $doctorFee);

        return app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), $doctor, 'walk_in', null, $user);
    }

    /** An unpaid armed consult fee means NO queue token at all — the
     *  patient can't reach the desk (or any lane) until the till
     *  settles it. */
    public function test_an_unpaid_consult_fee_holds_the_patient_out_of_triage(): void
    {
        $user = $this->makeUser();
        $visit = $this->heldVisit($user);

        $this->assertEquals(0, $visit->queueTokens()->count(),
            'unpaid consult fee must not reach any queue');
        $this->assertEquals('waiting_triage', $visit->fresh()->status);
        $this->assertEquals('unpaid', Invoice::where('visit_id', $visit->id)->sole()->status);
    }

    /** Full payment at the till issues the deferred desk token — the
     *  patient lands on the queue desk to be called. */
    public function test_paying_the_consult_fee_releases_the_triage_token(): void
    {
        $user = $this->makeUser();
        $visit = $this->heldVisit($user);
        $this->assertEquals(0, $visit->queueTokens()->count());

        app(\App\Services\CashierShiftService::class)->openShift($user, 100);
        $invoice = Invoice::where('visit_id', $visit->id)->sole();
        app(\App\Services\ChargeService::class)
            ->recordPayment($invoice, 500, 'cash', $user);

        $token = $visit->fresh()->queueTokens()->where('service_point', 'reception')->sole();
        $this->assertEquals('waiting', $token->status);
        $this->assertEquals('paid', $invoice->fresh()->status);
    }

    /** Part payment is still a debt — the queue stays shut. */
    public function test_a_part_payment_keeps_the_gate_held(): void
    {
        $user = $this->makeUser();
        $visit = $this->heldVisit($user);

        app(\App\Services\CashierShiftService::class)->openShift($user, 100);
        app(\App\Services\ChargeService::class)->recordPayment(
            Invoice::where('visit_id', $visit->id)->sole(), 200, 'cash', $user);

        $this->assertEquals(0, $visit->fresh()->queueTokens()->count());
    }

    /** Sponsor-papered bills aren't the patient's to pay — re-papering
     *  releases the gate with no money moved. */
    public function test_sponsor_papering_releases_the_gate(): void
    {
        $user = $this->makeUser();
        $visit = $this->heldVisit($user);

        $sponsor = \App\Models\Sponsor::create([
            'code' => 'NHIF'.fake()->unique()->numberBetween(10, 99),
            'name' => 'National Insurer', 'sponsor_type' => 'insurer', 'active' => true,
        ]);
        $link = \App\Models\PatientSponsor::create([
            'patient_id' => $visit->patient_id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'MBR-1', 'is_primary' => true,
        ]);
        app(\App\Services\ChargeService::class)
            ->assignPayer(Invoice::where('visit_id', $visit->id)->sole(), 'sponsor', $link, $user);

        $this->assertNotNull(
            $visit->fresh()->queueTokens()->where('service_point', 'reception')->first());
    }

    /** No armed consult fee → nothing to gate on — the desk token
     *  issues at check-in. */
    public function test_a_visit_without_an_armed_consult_fee_queues_straight_away(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkIn($user);

        $this->assertNotNull(
            $visit->queueTokens()->where('service_point', 'reception')->first());
    }

    /** A priced-at-zero consult line owes nothing — it can't hold the
     *  queue (unpriced catalogue rows never block the flow). */
    public function test_a_zero_priced_consult_line_does_not_hold_the_queue(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'consult_checkin', 0); // armed, no tariff row
        $doctor = $this->doctor($user, null);

        $visit = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), $doctor, 'walk_in', null, $user);

        $this->assertNotNull(
            $visit->queueTokens()->where('service_point', 'reception')->first());
    }

    // ---------- the reception calling desk (B3.2) ----------

    /** The desk call is the hand-off — it mints the visit's triage
     *  token, which is what makes the patient visible on the lane. */
    public function test_the_desk_call_hands_the_patient_to_the_triage_lane(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkIn($user);
        $service = app(VisitService::class);

        $this->assertNull($visit->currentToken('triage'));

        $service->call($visit->currentToken('reception'), $user);

        $triage = $visit->fresh()->currentToken('triage');
        $this->assertNotNull($triage);
        $this->assertEquals('waiting', $triage->status);
        $this->assertEquals('called', $visit->fresh()->currentToken('reception')->status);
    }

    /** No-answer at the desk pulls the handed-off triage token — the
     *  lane never calls a ghost; recall re-issues it. */
    public function test_desk_no_answer_pulls_the_triage_token_and_recall_remints(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkIn($user);
        $service = app(VisitService::class);

        $desk = $visit->currentToken('reception');
        $service->call($desk, $user);
        $service->noAnswer($desk->fresh(), $user);

        $this->assertEquals('skipped', $visit->fresh()->currentToken('triage')->status);

        $service->recall($desk->fresh(), $user);
        $reminted = $visit->fresh()->queueTokens()
            ->where('service_point', 'triage')->where('status', 'waiting')->sole();
        $this->assertEquals('waiting', $reminted->status);
    }

    /** The desk has no service step — start is refused there. */
    public function test_a_desk_token_can_never_enter_service(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkIn($user);
        $service = app(VisitService::class);

        $desk = $visit->currentToken('reception');
        $service->call($desk, $user);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->start($desk->fresh(), $user);
    }

    /** When the patient actually sits with the nurse (triage service
     *  starts), the desk's open announcement closes itself. */
    public function test_triage_service_start_closes_the_desk_call(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkIn($user);
        $service = app(VisitService::class);

        $service->call($visit->currentToken('reception'), $user);
        $triage = $visit->fresh()->currentToken('triage');
        $service->call($triage, $user);
        $service->start($triage->fresh(), $user);

        $this->assertEquals('done', $visit->fresh()->currentToken('reception')->status);
        $this->assertEquals('in_triage', $visit->fresh()->status);
    }
}
