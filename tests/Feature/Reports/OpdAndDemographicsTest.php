<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Gender;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\QueueToken;
use App\Models\ReferralSource;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Support\AgeBands;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.1 / B14.3 — the clinical reports: new-vs-revisit derivation,
 *  age×sex grids (dob + D-6 estimates), window-vs-census lenses,
 *  wait-time stats, cap gating, audited views, and CSV exports. */
class OpdAndDemographicsTest extends TestCase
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

    // --------------------------------------------------------------

    public function test_reports_require_their_view_caps(): void
    {
        $bare = $this->makeUser();
        $opd = $this->makeUser(['B14.1' => ['view']]);
        $demo = $this->makeUser(['B14.3' => ['view']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/daily-opd')->assertForbidden();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/demographics')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($opd)->get('/reports/daily-opd')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/DailyOpd'));
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($opd)->get('/reports/demographics')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($demo)->get('/reports/demographics')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/Demographics'));
    }

    public function test_daily_opd_new_vs_revisit_day_type_and_wait(): void
    {
        $from = now()->startOfMonth()->toDateString();
        $today = now()->toDateString();
        $src = ReferralSource::factory()->create(['company_id' => $this->company->id]);

        // Revisit patient: first-ever visit last month (outside window), one in-window.
        $old = $this->makePatient(['gender_id' => $this->gender('M')->id]);
        $this->makeVisit($old, now()->subMonth()->toDateString(), ['visit_type' => 'walk_in']);
        $this->makeVisit($old, $today.' 09:00:00', ['visit_type' => 'appointment']);

        // New patient: first-ever visit inside the window.
        $new = $this->makePatient(['referral_source_id' => $src->id, 'dob' => now()->subYears(3)->toDateString()]);
        $newVisit = $this->makeVisit($new, $today.' 10:00:00', ['visit_type' => 'emergency']);

        // A cancelled check-in — excluded from attendances.
        $cancelled = $this->makePatient();
        $this->makeVisit($cancelled, $today.' 11:00:00', ['status' => 'cancelled', 'cancelled_at' => $today.' 11:20:00', 'cancellation_reason' => 'left']);

        // Consultation queue wait — 45 minutes for the new visit.
        QueueToken::factory()->create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'visit_id' => $newVisit->id, 'service_point' => 'consultation',
            'token_number' => 7, 'queue_date' => $today,
            'called_at' => $today.' 10:45:00',
        ]);

        // Foreign-branch visit — must never leak into the rollup.
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $this->makeVisit($old, $today.' 12:00:00', ['branch_id' => $otherBranch->id]);

        $user = $this->makeUser(['B14.1' => ['view']]);
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($user)->get("/reports/daily-opd?from={$from}&to={$today}")
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('report.summary.attendances', 2)
                ->where('report.summary.new', 1)
                ->where('report.summary.revisit', 1)
                ->where('report.summary.cancelled', 1)
                ->where('report.summary.wait_avg_minutes', 45)
                ->where('report.summary.wait_median_minutes', 45)
                ->where('report.byDay.0.total', 2)
                ->etc());

        // Referral-source rows tie at 1 each — assert membership, not order.
        $report = app(\App\Services\DailyOpdReportService::class)->report($from, $today);
        $this->assertTrue(collect($report['byReferralSource'])->contains('name', $src->name));
        $this->assertSame(2, collect($report['byDoctor'])->sum('total'));
    }

    public function test_daily_opd_age_sex_grid_bands_correctly(): void
    {
        $today = now()->toDateString();
        $adult = $this->makePatient(['gender_id' => $this->gender('M')->id, 'dob' => now()->subYears(30)->toDateString()]);
        $child = $this->makePatient(['gender_id' => $this->gender('F')->id, 'dob' => now()->subYears(3)->toDateString()]);
        $unknownAge = $this->makePatient(['dob' => null, 'estimated_age_years' => null, 'estimated_age_months' => null]);

        $this->makeVisit($adult, $today.' 09:00:00');
        $this->makeVisit($child, $today.' 10:00:00');
        $this->makeVisit($unknownAge, $today.' 11:00:00');

        $report = app(\App\Services\DailyOpdReportService::class)->report($today, $today);
        $grid = collect($report['ageSex'])->keyBy('band');

        $this->assertSame(1, $grid['25–49']['male_new']);
        $this->assertSame(1, $grid['1–4']['female_new']);
        $this->assertSame(1, $grid['Not recorded']['female_new']); // unknown age, female
        $this->assertArrayHasKey('50–59', $grid->all()); // empty standard bands stay on the grid
        $this->assertSame(0, $grid['50–59']['total']);
    }

    public function test_demographics_window_vs_census_and_merged_exclusion(): void
    {
        $from = now()->startOfMonth()->toDateString();
        $today = now()->toDateString();

        // Census members registered before the window.
        $before = $this->makePatient(['registered_at' => now()->subMonth(), 'dob' => now()->subYears(40)->toDateString()]);
        // Registrants inside the window.
        $in = $this->makePatient(['registered_at' => $today.' 08:00:00', 'dob' => now()->subYears(20)->toDateString()]);
        $in2 = $this->makePatient(['registered_at' => $today.' 09:30:00', 'dob' => null, 'estimated_age_years' => 2]);
        // A merged record — excluded from the census (counted on survivor).
        $merged = $this->makePatient(['registered_at' => now()->subMonth()]);
        $merged->forceFill(['merged_into_id' => $before->id])->save();

        $report = app(\App\Services\DemographicsReportService::class)->report($from, $today);

        $this->assertSame(2, $report['summary']['registered']); // window only
        $this->assertSame(3, $report['summary']['census']); // before + in + in2 — merged excluded

        $windowBands = collect($report['window']['ageSex'])->keyBy('band');
        $this->assertSame(1, $windowBands['15–24']['total']);   // 20y
        $this->assertSame(1, $windowBands['1–4']['total']);     // est 2y

        $censusBands = collect($report['census']['ageSex'])->keyBy('band');
        $this->assertSame(1, $censusBands['25–49']['total']);   // 40y + 20y → wait, 20y is 15–24
    }

    public function test_patient_age_years_fallback_order(): void
    {
        $this->assertSame(30, $this->makePatient(['dob' => now()->subYears(30)->toDateString()])->ageYears());
        $this->assertSame(7, $this->makePatient(['dob' => null, 'estimated_age_years' => 7])->ageYears());
        $this->assertSame(0, $this->makePatient(['dob' => null, 'estimated_age_years' => null, 'estimated_age_months' => 4])->ageYears());
        $this->assertNull($this->makePatient(['dob' => null, 'estimated_age_years' => null, 'estimated_age_months' => null])->ageYears());
    }

    public function test_age_bands_labels_and_lookup(): void
    {
        $this->assertSame('Under 1', AgeBands::label(0));
        $this->assertSame('1–4', AgeBands::label(3));
        $this->assertSame('60+', AgeBands::label(88));
        $this->assertSame('Not recorded', AgeBands::label(null));
        $this->assertContains('Under 1', AgeBands::labels());
    }

    public function test_exports_gate_on_export_cap_and_stream_csv(): void
    {
        $viewer = $this->makeUser(['B14.1' => ['view']]);
        $exporter = $this->makeUser(['B14.1' => ['view', 'export'], 'B14.3' => ['view', 'export']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/daily-opd-export')->assertForbidden();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/demographics-export')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $r1 = $this->actingAs($exporter)->get('/reports/daily-opd-export')->assertOk();
        $this->assertStringContainsString('text/csv', $r1->headers->get('content-type'));
        $this->assertStringContainsString('daily-opd', $r1->headers->get('content-disposition'));

        TenantContext::set($this->company->id, $this->branch->id);
        $r2 = $this->actingAs($exporter)->get('/reports/demographics-export')->assertOk();
        $this->assertStringContainsString('text/csv', $r2->headers->get('content-type'));
    }

    public function test_views_and_exports_are_audited(): void
    {
        $user = $this->makeUser(['B14.1' => ['view', 'export'], 'B14.3' => ['view']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($user)->get('/reports/daily-opd')->assertOk();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($user)->get('/reports/daily-opd-export')->assertOk();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($user)->get('/reports/demographics')->assertOk();

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B14.1']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B14.1']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B14.3']);
    }
}
