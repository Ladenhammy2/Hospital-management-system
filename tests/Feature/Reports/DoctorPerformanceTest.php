<?php

namespace Tests\Feature\Reports;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\DoctorProfile;
use App\Models\Encounter;
use App\Models\Gender;
use App\Models\ImagingOrder;
use App\Models\LabOrder;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\Prescription;
use App\Models\QueueToken;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.4 — doctor performance: encounter-doctor attribution, duration
 *  and unsigned-consult math, queue wait on the visit's assigned
 *  doctor, appointment reliability, per-encounter ordering intensity,
 *  the single-doctor drill filter, and cap gating. */
class DoctorPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $this->branch->id);
    }

    protected function makeUser(array $caps = []): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();

        if ($caps) {
            $role = new Role;
            $role->forceFill([
                'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
                'data_scope' => 'facility', 'active' => true, 'company_id' => $this->company->id,
            ]);
            $role->save();
            foreach ($caps as $key => $list) {
                RolePermission::create(array_merge(
                    ['role_id' => $role->id, 'page_key' => $key],
                    collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                        ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $list)])->all()
                ));
            }
            $user->forceFill(['primary_role_id' => $role->id])->save();
        }

        return $user;
    }

    protected function makePatient(array $attrs = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'gender_id' => Gender::factory()->create(['company_id' => $this->company->id, 'standard_code' => 'F'])->id,
            'location_id' => Location::factory()->create(['company_id' => $this->company->id])->id,
            'patient_category_id' => PatientCategory::factory()->create(['company_id' => $this->company->id])->id,
            'nok_relationship_id' => RelationshipType::factory()->create(['company_id' => $this->company->id])->id,
        ], $attrs));
    }

    protected function makeDoctor(string $name): DoctorProfile
    {
        return DoctorProfile::factory()->create([
            'company_id' => $this->company->id,
            'name' => $name,
            'active' => true,
        ]);
    }

    protected function makeVisit(Patient $patient, string $arrived, array $attrs = []): Visit
    {
        return Visit::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'patient_id' => $patient->id,
            'visit_number' => 'VIS-'.fake()->unique()->numerify('######'),
            'doctor_profile_id' => null,
            'open_key' => null,
            'status' => 'completed',
            'arrived_at' => $arrived,
            'completed_at' => $arrived,
        ], $attrs));
    }

    protected function makeEncounter(Visit $visit, ?DoctorProfile $doctor, string $started, ?string $ended = null, array $attrs = []): Encounter
    {
        return Encounter::factory()->create(array_merge([
            'visit_id' => $visit->id,
            'doctor_profile_id' => $doctor?->id,
            'started_at' => $started,
            'ended_at' => $ended,
        ], $attrs));
    }

    // --------------------------------------------------------------

    public function test_report_requires_view_cap_and_renders(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.4' => ['view']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/doctor-performance')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/doctor-performance')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/DoctorPerformance'));
    }

    public function test_attributes_to_the_encounters_doctor_not_the_visits(): void
    {
        $today = now()->toDateString();
        $assigned = $this->makeDoctor('Dr Assigned');
        $covering = $this->makeDoctor('Dr Covering');

        // Visit triage-assigned to "Assigned" but the covering doctor ran the encounter.
        $visit = $this->makeVisit($this->makePatient(), $today.' 09:00:00', ['doctor_profile_id' => $assigned->id]);
        $this->makeEncounter($visit, $covering, $today.' 09:30:00', $today.' 09:50:00');

        $report = app(\App\Services\DoctorPerformanceReportService::class)->report($today, $today);

        $row = collect($report['rows'])->firstWhere('doctor', 'Dr Covering');
        $this->assertNotNull($row);
        $this->assertSame(1, $row['consults']);
        $this->assertSame(20, $row['avg_consult_min']);
        $this->assertSame(0, $row['unsigned']);
        $this->assertNull(collect($report['rows'])->firstWhere('doctor', 'Dr Assigned'));
    }

    public function test_volume_splits_durations_wait_and_activity(): void
    {
        $today = now()->toDateString();
        $doc = $this->makeDoctor('Dr Busy');
        $p1 = $this->makePatient();
        $p2 = $this->makePatient();

        // Two closed consults + one open one; p1's second visit = revisit.
        $v1 = $this->makeVisit($p1, $today.' 08:00:00', ['doctor_profile_id' => $doc->id]);
        $v2 = $this->makeVisit($p1, $today.' 14:00:00', ['doctor_profile_id' => $doc->id]);
        $v3 = $this->makeVisit($p2, $today.' 10:00:00', ['doctor_profile_id' => $doc->id]);

        $e1 = $this->makeEncounter($v1, $doc, $today.' 08:10:00', $today.' 08:30:00');
        $this->makeEncounter($v2, $doc, $today.' 14:10:00', $today.' 14:50:00'); // 40 min
        $e3 = $this->makeEncounter($v3, $doc, $today.' 10:10:00'); // still open

        // Consultation wait on the assigned doctor's visit.
        QueueToken::factory()->create([
            'visit_id' => $v1->id, 'service_point' => 'consultation', 'status' => 'done',
            'called_at' => $v1->arrived_at->copy()->addMinutes(25), 'queue_date' => $today,
        ]);

        // Clinical + ordering activity on e1.
        $code = DiagnosisCode::factory()->create(['company_id' => $this->company->id, 'notifiable' => false]);
        Diagnosis::factory()->create(['encounter_id' => $e1->id, 'diagnosis_code_id' => $code->id, 'type' => 'primary', 'status' => 'active']);
        Diagnosis::factory()->create(['encounter_id' => $e1->id, 'diagnosis_code_id' => null, 'other_diagnosis' => 'Rash', 'type' => 'primary', 'status' => 'active']);
        Diagnosis::factory()->create(['encounter_id' => $e1->id, 'diagnosis_code_id' => $code->id, 'type' => 'differential', 'status' => 'active']);
        LabOrder::factory()->create(['encounter_id' => $e1->id]);
        ImagingOrder::factory()->create(['encounter_id' => $e1->id, 'status' => 'cancelled']); // excluded
        Prescription::factory()->create(['encounter_id' => $e1->id, 'status' => 'signed']);
        Prescription::factory()->create(['encounter_id' => $e1->id, 'status' => 'draft']); // excluded

        // Appointment book: 2 kept, 1 no-show → 67%.
        $clinic = Clinic::factory()->create(['company_id' => $this->company->id]);
        foreach (['completed', 'completed', 'no_show', 'cancelled'] as $st) {
            Appointment::factory()->create([
                'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
                'patient_id' => $p1->id, 'doctor_profile_id' => $doc->id, 'clinic_id' => $clinic->id,
                'appointment_date' => $today, 'status' => $st,
            ]);
        }

        $report = app(\App\Services\DoctorPerformanceReportService::class)->report($today, $today);
        $row = collect($report['rows'])->firstWhere('doctor', 'Dr Busy');

        $this->assertSame(3, $row['consults']);
        $this->assertSame(2, $row['patients']);
        $this->assertSame(2, $row['new']); // v1 and v3 are each patient's first-ever visit
        $this->assertSame(1, $row['revisit']);
        $this->assertSame(30, $row['avg_consult_min']); // (20+40)/2 — open one excluded
        $this->assertSame(1, $row['unsigned']);
        $this->assertSame(25, $row['avg_wait_min']);
        $this->assertSame(3.0, $row['consults_per_day']); // 3 consults / 1 worked day
        $this->assertSame(4, $row['appts_booked']);
        $this->assertSame(2, $row['appts_completed']);
        $this->assertSame(1, $row['appts_no_show']);
        $this->assertSame(67, $row['appt_kept_pct']);
        $this->assertSame(2, $row['dx_entered']); // differential excluded
        $this->assertSame(50, $row['dx_coded_pct']); // 1 coded of 2 counted
        $this->assertSame(1, $row['lab_orders']);
        $this->assertSame(0, $row['imaging_orders']); // cancelled excluded
        $this->assertSame(1, $row['rx_signed']); // draft excluded
    }

    public function test_doctor_filter_and_foreign_branch(): void
    {
        $today = now()->toDateString();
        $doc = $this->makeDoctor('Dr Local');
        $other = $this->makeDoctor('Dr Other');
        $patient = $this->makePatient();

        $this->makeEncounter($this->makeVisit($patient, $today.' 09:00:00'), $doc, $today.' 09:10:00', $today.' 09:25:00');
        $this->makeEncounter($this->makeVisit($patient, $today.' 10:00:00'), $other, $today.' 10:10:00', $today.' 10:20:00');

        // Foreign-branch encounter attributed to our doctor — invisible.
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $foreignVisit = $this->makeVisit($patient, $today.' 11:00:00', ['branch_id' => $otherBranch->id]);
        Encounter::factory()->create([
            'visit_id' => $foreignVisit->id, 'doctor_profile_id' => $doc->id,
            'company_id' => $this->company->id, 'branch_id' => $otherBranch->id,
            'started_at' => $today.' 11:10:00', 'ended_at' => $today.' 11:20:00',
        ]);

        $svc = app(\App\Services\DoctorPerformanceReportService::class);
        $all = $svc->report($today, $today);
        $this->assertSame(2, $all['summary']['doctors']);
        $this->assertSame(1, collect($all['rows'])->firstWhere('doctor', 'Dr Local')['consults']);

        $filtered = $svc->report($today, $today, $doc->id);
        $this->assertSame(1, $filtered['summary']['doctors']);
        $this->assertSame('Dr Local', $filtered['rows'][0]['doctor']);

        // HTTP filter path too.
        $viewer = $this->makeUser(['B14.4' => ['view']]);
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)
            ->get("/reports/doctor-performance?doctor_profile_id={$doc->id}")
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/DoctorPerformance')
                ->where('filters.doctor_profile_id', $doc->id));
    }

    public function test_exports_gate_and_audit(): void
    {
        $viewer = $this->makeUser(['B14.4' => ['view']]);
        $both = $this->makeUser(['B14.4' => ['view', 'export']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/doctor-performance-export')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($both)->get('/reports/doctor-performance')->assertOk();
        TenantContext::set($this->company->id, $this->branch->id);
        $r = $this->actingAs($both)->get('/reports/doctor-performance-export')->assertOk();
        $this->assertStringContainsString('text/csv', $r->headers->get('content-type'));

        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B14.4']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B14.4']);
    }
}
