<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Encounter;
use App\Models\Gender;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.2 / B14.9 — morbidity + notifiable: encounter×code case dedupe,
 *  counted-type and status filters, the disease × age-band grid, ISO
 *  week bucketing, the surveillance case register, cap gating. */
class MorbidityAndNotifiableTest extends TestCase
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

    protected function gender(string $standard): Gender
    {
        return Gender::firstOrCreate(
            ['company_id' => $this->company->id, 'standard_code' => $standard],
            ['code' => $standard, 'name' => $standard.' gender', 'active' => true]
        );
    }

    protected function makePatient(array $attrs = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'gender_id' => $this->gender('F')->id,
            'location_id' => Location::factory()->create(['company_id' => $this->company->id])->id,
            'patient_category_id' => PatientCategory::factory()->create(['company_id' => $this->company->id])->id,
            'nok_relationship_id' => RelationshipType::factory()->create(['company_id' => $this->company->id])->id,
        ], $attrs));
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

    protected function makeEncounter(Visit $visit): Encounter
    {
        return Encounter::factory()->create(['visit_id' => $visit->id]);
    }

    protected function makeCode(array $attrs = []): DiagnosisCode
    {
        return DiagnosisCode::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'notifiable' => false,
        ], $attrs));
    }

    protected function diagnose(Encounter $enc, array $attrs = []): Diagnosis
    {
        return Diagnosis::factory()->create(array_merge([
            'encounter_id' => $enc->id,
            'diagnosis_code_id' => $this->makeCode()->id,
            'type' => 'primary',
            'status' => 'active',
            'notifiable' => false,
        ], $attrs));
    }

    // --------------------------------------------------------------

    public function test_reports_require_their_view_caps(): void
    {
        $bare = $this->makeUser();
        $morb = $this->makeUser(['B14.2' => ['view']]);
        $noti = $this->makeUser(['B14.9' => ['view']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/morbidity')->assertForbidden();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/notifiable-diseases')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($morb)->get('/reports/morbidity')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/Morbidity'));
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($morb)->get('/reports/notifiable-diseases')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($noti)->get('/reports/notifiable-diseases')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/Notifiable'));
    }

    public function test_morbidity_dedupes_per_encounter_and_counts_types(): void
    {
        $today = now()->toDateString();
        $patient = $this->makePatient(['dob' => now()->subYears(30)->toDateString()]);

        $v1 = $this->makeVisit($patient, $today.' 09:00:00');
        $e1 = $this->makeEncounter($v1);
        $v2 = $this->makeVisit($patient, $today.' 15:00:00');
        $e2 = $this->makeEncounter($v2);

        $malaria = $this->makeCode(['code' => 'B54', 'name' => 'Malaria, unspecified']);

        // Same code on two separate visits → 2 cases.
        $this->diagnose($e1, ['diagnosis_code_id' => $malaria->id, 'type' => 'primary']);
        $this->diagnose($e2, ['diagnosis_code_id' => $malaria->id, 'type' => 'provisional']);
        // Same code twice on one encounter → still 1 case.
        $this->diagnose($e1, ['diagnosis_code_id' => $malaria->id, 'type' => 'primary', 'rank' => 1]);

        // Excluded rows: withdrawn, differential, free-text (own register).
        $this->diagnose($e1, ['status' => 'withdrawn']);
        $this->diagnose($e1, ['type' => 'differential']);
        $this->diagnose($e1, ['diagnosis_code_id' => null, 'other_diagnosis' => 'Suspected flu']);

        $report = app(\App\Services\MorbidityReportService::class)->report($today, $today);

        $this->assertSame(2, $report['summary']['coded_cases']);
        $this->assertSame(1, $report['summary']['freetext_cases']);
        $this->assertSame(3, $report['summary']['cases']);
        $this->assertSame(1, $report['summary']['patients']);
        $this->assertSame(1, $report['summary']['diseases']);

        $row = collect($report['grid'])->firstWhere('code', 'B54');
        $this->assertNotNull($row);
        $this->assertSame(2, $row['total']);
        $this->assertSame(2, $row['female']);
        $this->assertSame(2, $row['bands']['25–49']);

        $this->assertSame('Suspected flu', $report['freetext'][0]['text']);
        $this->assertSame(1, $report['freetext'][0]['cases']);
    }

    public function test_morbidity_excludes_other_branches_and_out_of_window(): void
    {
        $today = now()->toDateString();
        $patient = $this->makePatient();
        $enc = $this->makeEncounter($this->makeVisit($patient, $today.' 09:00:00'));
        $this->diagnose($enc);

        // Diagnosis on a foreign-branch encounter — the branch scope
        // on `diagnoses` must hide it entirely.
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $foreignVisit = $this->makeVisit($patient, $today.' 10:00:00', ['branch_id' => $otherBranch->id]);
        $foreignEnc = Encounter::factory()->create(['visit_id' => $foreignVisit->id]);
        Diagnosis::factory()->create([
            'encounter_id' => $foreignEnc->id, 'diagnosis_code_id' => $this->makeCode()->id,
            'company_id' => $this->company->id, 'branch_id' => $otherBranch->id,
            'type' => 'primary', 'status' => 'active',
        ]);

        // Out-of-window diagnosis — visit arrived last month.
        $oldEnc = $this->makeEncounter($this->makeVisit($patient, now()->subMonth()->toDateString()));
        $this->diagnose($oldEnc);

        $report = app(\App\Services\MorbidityReportService::class)->report($today, $today);
        $this->assertSame(1, $report['summary']['coded_cases']);
    }

    public function test_notifiable_weekly_bucketing_and_case_register(): void
    {
        // Two ISO weeks in-window: this week and last week.
        $thisWeek = now()->startOfWeek()->toDateString();
        $lastWeek = now()->subWeek()->startOfWeek()->toDateString();
        $from = now()->subMonth()->toDateString(); // always covers both weeks
        $to = now()->toDateString();

        $pM = $this->makePatient(['gender_id' => $this->gender('M')->id, 'dob' => now()->subYears(30)->toDateString()]);
        $pF = $this->makePatient(['dob' => now()->subYears(2)->toDateString()]);

        $cholera = $this->makeCode(['code' => 'A00', 'name' => 'Cholera', 'notifiable' => true]);
        $plain = $this->makeCode(['code' => 'J06.9', 'name' => 'URI']); // not notifiable

        $eA = $this->makeEncounter($this->makeVisit($pM, $thisWeek.' 09:00:00'));
        $this->diagnose($eA, ['diagnosis_code_id' => $cholera->id, 'notifiable' => true]);
        $eB = $this->makeEncounter($this->makeVisit($pF, $lastWeek.' 09:00:00'));
        $this->diagnose($eB, ['diagnosis_code_id' => $cholera->id, 'notifiable' => true]);
        // A non-notifiable diagnosis on the same code's sibling — excluded.
        $this->diagnose($eA, ['diagnosis_code_id' => $plain->id, 'notifiable' => false]);
        // A notifiable diagnosis that isn't counted (differential) — excluded.
        $this->diagnose($eA, ['diagnosis_code_id' => $cholera->id, 'type' => 'differential', 'notifiable' => true]);

        $report = app(\App\Services\NotifiableReportService::class)->report($from, $to);

        $this->assertSame(2, $report['summary']['cases']);
        $this->assertSame(1, $report['summary']['diseases']);
        $this->assertSame(2, $report['summary']['weeks_with_cases']);

        $weeks = collect($report['byWeek']);
        $this->assertSame(2, $weeks->count());
        $thisWeekRow = $weeks->firstWhere('week', now()->format('o-\WW'));
        $this->assertNotNull($thisWeekRow);
        $this->assertSame(1, $thisWeekRow['male']);
        $this->assertSame(1, $thisWeekRow['five_plus']);
        $lastWeekRow = $weeks->firstWhere('week', now()->subWeek()->format('o-\WW'));
        $this->assertSame(1, $lastWeekRow['under5']); // the 2y-old child
        $this->assertSame(1, $lastWeekRow['female']);

        $line = collect($report['cases'])->firstWhere('mrn', $pF->mrn);
        $this->assertNotNull($line);
        $this->assertStringContainsString('A00', $line['disease']);
        $this->assertSame($pF->fullName(), $line['patient']);
        $this->assertSame('F', $line['sex']);
        $this->assertStringContainsString('2', (string) $line['age']); // "2 y"
    }

    public function test_exports_gate_and_audit(): void
    {
        $viewer = $this->makeUser(['B14.2' => ['view']]);
        $both = $this->makeUser(['B14.2' => ['view', 'export'], 'B14.9' => ['view', 'export']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/morbidity-export')->assertForbidden();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/notifiable-diseases-export')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $r = $this->actingAs($both)->get('/reports/morbidity-export')->assertOk();
        $this->assertStringContainsString('text/csv', $r->headers->get('content-type'));
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($both)->get('/reports/notifiable-diseases-export')->assertOk();

        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B14.2']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B14.9']);
    }
}
