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
use App\Services\Dhis2ExportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.10 — MoH / DHIS2 export: month resolution, the band×sex
 *  dataValue cells, orgUnit resolution order, indicator dataElements,
 *  zero suppression/emit, CSV+JSON shapes, cap gating, audit. */
class Dhis2ExportTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'FAC01']);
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

    protected function diagnoseOn(Visit $visit, string $icd, array $attrs = []): Diagnosis
    {
        $code = DiagnosisCode::firstOrCreate(
            ['company_id' => $this->company->id, 'code' => $icd],
            ['name' => 'Disease '.$icd, 'active' => true, 'notifiable' => false]
        );

        return Diagnosis::factory()->create(array_merge([
            'encounter_id' => Encounter::factory()->create(['visit_id' => $visit->id])->id,
            'diagnosis_code_id' => $code->id,
            'type' => 'primary',
            'status' => 'active',
            'notifiable' => false,
        ], $attrs));
    }

    /** Values indexed by "element|combo" for assertion. */
    protected function valueMap(array $dataset): array
    {
        return collect($dataset['dataValues'])
            ->mapWithKeys(fn ($v) => [$v['dataElement'].'|'.$v['categoryOptionCombo'] => $v['value']])
            ->all();
    }

    // --------------------------------------------------------------

    public function test_view_and_export_caps_gate_the_routes(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.10' => ['view']]);
        $exporter = $this->makeUser(['B14.10' => ['export']]);
        $month = now()->subMonth()->format('Y-m');

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/dhis2')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/dhis2')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/Dhis2'));

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get("/reports/dhis2-export?month={$month}")->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $r = $this->actingAs($exporter)->get("/reports/dhis2-export?month={$month}");
        $r->assertOk();
        $this->assertStringContainsString('text/csv', $r->headers->get('content-type'));
    }

    public function test_month_validation_and_partial_flag(): void
    {
        $svc = app(Dhis2ExportService::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $svc->dataset('not-a-month');
    }

    public function test_future_month_rejected_and_partial_flagged(): void
    {
        $svc = app(Dhis2ExportService::class);

        $this->assertTrue($svc->dataset(now()->format('Y-m'))['partial']);   // in progress
        $this->assertFalse($svc->dataset(now()->subMonth()->format('Y-m'))['partial']);

        try {
            $svc->dataset(now()->addMonth()->format('Y-m'));
            $this->fail('Future month should have thrown.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_morbidity_cells_and_icd_map(): void
    {
        $month = now()->subMonth();
        $mid = $month->copy()->day(15)->format('Y-m-d').' 10:00:00';

        // B54 malaria: M age-3 (1_4 band), F age-30 ×2 (25_49).
        $m3 = $this->makePatient(['gender_id' => $this->gender('M')->id, 'dob' => now()->subYears(3)]);
        $f30a = $this->makePatient(['dob' => now()->subYears(30)]);
        $f30b = $this->makePatient(['dob' => now()->subYears(30)]);
        $this->diagnoseOn($this->makeVisit($m3, $mid), 'B54');
        $this->diagnoseOn($this->makeVisit($f30a, $mid), 'B54');
        $this->diagnoseOn($this->makeVisit($f30b, $mid), 'B54');

        // J06.9 URI: M age-70 (60P). Dots in the code prove the
        // config-map lookup uses array access, not dot-notation.
        $m70 = $this->makePatient(['gender_id' => $this->gender('M')->id, 'dob' => now()->subYears(70)]);
        $this->diagnoseOn($this->makeVisit($m70, $mid), 'J06.9');

        // Excluded: withdrawn + differential + free-text + other month.
        $this->diagnoseOn($this->makeVisit($m3, $mid), 'A09', ['status' => 'withdrawn']);
        $this->diagnoseOn($this->makeVisit($m3, $mid), 'R50', ['type' => 'differential']);
        $this->diagnoseOn($this->makeVisit($m3, $mid), 'ZZZ', ['diagnosis_code_id' => null, 'other_diagnosis' => 'Free text dx']);
        $this->diagnoseOn($this->makeVisit($m3, now()->subMonths(4)->format('Y-m-d').' 10:00:00'), 'B54');

        $d = app(Dhis2ExportService::class)->dataset($month->format('Y-m'));
        $map = $this->valueMap($d);

        $this->assertSame($month->format('Ym'), $d['period']);
        $this->assertSame('MOH_OPD_MONTHLY', $d['dataSet']);
        $this->assertSame(1, $map['DX_B54|AGE_1_4_M']);
        $this->assertSame(2, $map['DX_B54|AGE_25_49_F']);
        $this->assertSame(1, $map['DX_J06.9|AGE_60P_M']);
        $this->assertSame(2, $d['meta']['diseases']);

        // Zeros suppressed — no value-0 morbidity rows.
        $this->assertSame(0, collect($d['dataValues'])->where('section', 'morbidity')->where('value', 0)->count());

        // icd_map override wins.
        config(['dhis2.icd_map' => ['B54' => 'MALARIA_DE']]);
        $map2 = $this->valueMap(app(Dhis2ExportService::class)->dataset($month->format('Y-m')));
        $this->assertSame(1, $map2['MALARIA_DE|AGE_1_4_M']);
        $this->assertArrayNotHasKey('DX_B54|AGE_1_4_M', $map2);
    }

    public function test_emit_zeros_pads_full_band_sex_rows(): void
    {
        $month = now()->subMonth();
        $mid = $month->copy()->day(15)->format('Y-m-d').' 10:00:00';
        $p = $this->makePatient(['gender_id' => $this->gender('M')->id, 'dob' => now()->subYears(3)]);
        $this->diagnoseOn($this->makeVisit($p, $mid), 'B54');

        config(['dhis2.emit_zeros' => true]);
        $d = app(Dhis2ExportService::class)->dataset($month->format('Y-m'));

        // Default bands: 7 configured + UNKNOWN = 8 slugs × 3 sexes.
        $b54 = collect($d['dataValues'])
            ->where('section', 'morbidity')->where('dataElement', 'DX_B54');
        $this->assertCount(24, $b54);
        $this->assertSame(23, $b54->where('value', 0)->count());
        $this->assertSame(1, $b54->firstWhere('categoryOptionCombo', 'AGE_1_4_M')['value']);
    }

    public function test_org_unit_resolution_order(): void
    {
        $svc = app(Dhis2ExportService::class);
        $month = now()->subMonth()->format('Y-m');

        // Branch fallback.
        $d = $svc->dataset($month);
        $this->assertSame('FAC01', $d['orgUnit']);
        $this->assertSame('branch', $d['orgUnitSource']);

        // Location moh_code wins.
        $loc = Location::factory()->create(['company_id' => $this->company->id, 'moh_code' => 'MOH-FAC-9']);
        $loc->facilities()->attach($this->branch->id);
        $d = $svc->dataset($month);
        $this->assertSame('MOH-FAC-9', $d['orgUnit']);
        $this->assertSame('location', $d['orgUnitSource']);

        // Config wins over everything.
        config(['dhis2.org_unit' => 'CFG-OU-1']);
        $d = $svc->dataset($month);
        $this->assertSame('CFG-OU-1', $d['orgUnit']);
        $this->assertSame('config', $d['orgUnitSource']);
    }

    public function test_attendance_indicators(): void
    {
        $month = now()->subMonth();
        $mid = $month->copy()->day(15)->format('Y-m-d').' 10:00:00';

        $new = $this->makePatient(['gender_id' => $this->gender('M')->id]);
        $old = $this->makePatient();
        $this->makeVisit($old, now()->subMonths(3)->format('Y-m-d').' 09:00:00'); // earlier visit → revisit
        $this->makeVisit($new, $mid);
        $this->makeVisit($old, $mid);
        $this->makeVisit($new, $mid, ['status' => 'cancelled']);            // excluded

        $map = $this->valueMap(app(Dhis2ExportService::class)->dataset($month->format('Y-m')));

        $this->assertSame(2, $map['OPD_TOTAL|default']);
        $this->assertSame(1, $map['OPD_NEW|default']);
        $this->assertSame(1, $map['OPD_REVISIT|default']);
        $this->assertSame(1, $map['OPD_M|default']);
        $this->assertSame(1, $map['OPD_F|default']);
        $this->assertSame(0, $map['OPD_U|default'] ?? 0);
    }

    public function test_csv_and_json_export_shapes_and_audit(): void
    {
        $exporter = $this->makeUser(['B14.10' => ['export']]);
        $month = now()->subMonth();

        $p = $this->makePatient(['gender_id' => $this->gender('M')->id, 'dob' => now()->subYears(40)]);
        $this->diagnoseOn($this->makeVisit($p, $month->copy()->day(10)->format('Y-m-d').' 08:00:00'), 'B54');

        TenantContext::set($this->company->id, $this->branch->id);
        $csv = $this->actingAs($exporter)->get("/reports/dhis2-export?month={$month->format('Y-m')}&format=csv");
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('content-type'));
        $body = $csv->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim($body))));
        $this->assertSame('dataelement,period,orgunit,catoptcombo,attroptcombo,value,storedby,lastupdated,comment',
            str_replace('"', '', $lines[0]));
        $this->assertStringContainsString('DX_B54', $body);
        $this->assertStringContainsString($month->format('Ym'), $body);
        $this->assertStringContainsString('FAC01', $body);

        TenantContext::set($this->company->id, $this->branch->id);
        $json = $this->actingAs($exporter)->get("/reports/dhis2-export?month={$month->format('Y-m')}&format=json");
        $json->assertOk()->assertHeader('content-type', 'application/json');
        $payload = $json->json();
        $this->assertSame('MOH_OPD_MONTHLY', $payload['dataSet']);
        $this->assertSame($month->format('Ym'), $payload['period']);
        $this->assertSame('FAC01', $payload['orgUnit']);
        $cell = collect($payload['dataValues'])->firstWhere('dataElement', 'DX_B54');
        $this->assertSame(['dataElement', 'categoryOptionCombo', 'value'], array_keys($cell)); // canonical only
        $this->assertSame(1, $cell['value']);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'export', 'page_key' => 'B14.10',
        ]);
    }

    public function test_view_is_audited(): void
    {
        $viewer = $this->makeUser(['B14.10' => ['view']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/dhis2')->assertOk();

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B14.10']);
    }

    public function test_foreign_branch_cases_are_excluded(): void
    {
        $month = now()->subMonth();
        $mid = $month->copy()->day(15)->format('Y-m-d').' 10:00:00';
        $p = $this->makePatient(['dob' => now()->subYears(30)]);
        $this->diagnoseOn($this->makeVisit($p, $mid), 'B54');

        $other = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::flush();
        TenantContext::set($this->company->id, $other->id);
        $fp = Patient::factory()->create([
            'gender_id' => $this->gender('F')->id,
            'location_id' => Location::factory()->create(['company_id' => $this->company->id])->id,
            'patient_category_id' => PatientCategory::factory()->create(['company_id' => $this->company->id])->id,
            'nok_relationship_id' => RelationshipType::factory()->create(['company_id' => $this->company->id])->id,
        ]);
        $this->diagnoseOn(Visit::factory()->create([
            'patient_id' => $fp->id, 'visit_number' => 'VIS-F1',
            'doctor_profile_id' => null, 'open_key' => null,
            'status' => 'completed', 'arrived_at' => $mid, 'completed_at' => $mid,
        ]), 'A00');
        TenantContext::flush();
        TenantContext::set($this->company->id, $this->branch->id);

        $d = app(Dhis2ExportService::class)->dataset($month->format('Y-m'));
        $map = $this->valueMap($d);
        $this->assertSame(1, $map['DX_B54|AGE_25_49_F']);
        $this->assertTrue(collect($d['dataValues'])->where('dataElement', 'DX_A00')->isEmpty());
        $this->assertSame(1, $d['meta']['diseases']);
    }
}
