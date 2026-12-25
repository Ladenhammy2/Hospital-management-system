<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\DoctorProfile;
use App\Models\Drug;
use App\Models\Encounter;
use App\Models\Gender;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\Payment;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Staff;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Visit;
use App\Services\ManagementDashboardService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.11 — Management dashboard: the oversight page consumes each
 *  owning report service for its headline numbers and adds the few
 *  cross-module signals with no owner (notifiable count, stale
 *  unsigned encounters, receivables, leaderboards). */
class ManagementDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $collector;
    protected Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        $this->store = Store::factory()->create(['company_id' => $this->company->id]);
        $this->collector = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $this->collector->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();
        $this->collector->assignedStores()->attach($this->store->id);
        TenantContext::set($this->company->id, $this->branch->id);
    }

    protected function makeUser(array $caps = [], ?Store $store = null): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();
        if ($store) {
            $user->assignedStores()->attach($store->id);
        }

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

    protected function seedSignal(): array
    {
        $today = today();
        $at = $today->format('Y-m-d').' 10:00:00';

        // 2 attendances (one new, one revisit via an earlier visit).
        $newP = $this->makePatient(['gender_id' => $this->gender('M')->id, 'dob' => now()->subYears(30)]);
        $oldP = $this->makePatient(['dob' => now()->subYears(50)]);
        $this->makeVisit($oldP, $today->copy()->subMonths(2)->format('Y-m-d').' 09:00:00');
        $v1 = $this->makeVisit($newP, $at);
        $this->makeVisit($oldP, $at);

        // 1 consult on the new patient's visit → doctor leaderboard.
        $doc = DoctorProfile::factory()->create(['company_id' => $this->company->id, 'name' => 'Dr Alpha']);
        Encounter::factory()->create([
            'visit_id' => $v1->id, 'doctor_profile_id' => $doc->id,
            'started_at' => $at, 'ended_at' => $today->format('Y-m-d').' 10:30:00',
        ]);

        // 1 notifiable diagnosis on that encounter → alert.
        $code = DiagnosisCode::factory()->create(['company_id' => $this->company->id, 'code' => 'A00', 'notifiable' => true]);
        Diagnosis::factory()->create([
            'encounter_id' => Encounter::where('visit_id', $v1->id)->first()->id,
            'diagnosis_code_id' => $code->id, 'type' => 'primary',
            'status' => 'active', 'notifiable' => true,
        ]);

        // Revenue: invoice 400 billed today + payment 250 → net 400, collected 250.
        $inv = Invoice::create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'invoice_number' => 'INV-'.fake()->unique()->numerify('######'),
            'patient_id' => $newP->id, 'visit_id' => $v1->id, 'payer' => 'patient',
            'status' => 'open', 'total' => 400, 'paid_total' => 250,
        ]);
        InvoiceItem::create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'invoice_id' => $inv->id, 'description' => 'Consult', 'quantity' => 1,
            'unit_price' => 400, 'total' => 400, 'source_type' => 'service_item',
        ]);
        Payment::create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'receipt_number' => 'RCP-'.fake()->unique()->numerify('######'),
            'invoice_id' => $inv->id, 'amount' => 250, 'method' => 'cash',
            'status' => 'posted', 'received_at' => $at, 'received_by' => $this->collector->id,
        ]);

        // Lab: 1 ordered item still open → backlog.
        $order = LabOrder::factory()->create([
            'encounter_id' => Encounter::where('visit_id', $v1->id)->first()->id,
            'ordered_by' => $this->collector->id, 'ordered_at' => now()->subHours(30),
        ]);
        LabOrderItem::factory()->create([
            'lab_order_id' => $order->id,
            'lab_test_id' => LabTest::factory()->create(['company_id' => $this->company->id])->id,
            'status' => 'ordered',
        ]);

        // Expiry: batch expiring in 15d with 10 units.
        $batch = PharmacyBatch::create([
            'store_id' => $this->store->id,
            'drug_id' => Drug::factory()->create(['company_id' => $this->company->id])->id,
            'batch_no' => 'B-DASH-1', 'expires_at' => today()->addDays(15)->toDateString(),
            'received_at' => today()->subMonth()->toDateString(), 'unit_cost' => 5,
            'supplier_id' => Supplier::create([
                'company_id' => $this->company->id, 'code' => 'S-D1',
                'name' => 'Supp', 'active' => true,
            ])->id,
            'quarantined' => false, 'active' => true,
        ]);
        PharmacyStockMovement::create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'store_id' => $this->store->id, 'pharmacy_batch_id' => $batch->id,
            'drug_id' => $batch->drug_id, 'quantity' => 10,
            'type' => 'receipt',
        ]);

        return [$v1, $oldP];
    }

    // --------------------------------------------------------------

    public function test_view_cap_gates_the_page(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.11' => ['view']], $this->store);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/statistics')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/statistics')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Statistics'));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B14.11']);
    }

    public function test_kpis_match_seeded_activity(): void
    {
        $this->seedSignal();
        $actor = $this->makeUser(['B14.11' => ['view']], $this->store);
        TenantContext::set($this->company->id, $this->branch->id);

        $r = app(ManagementDashboardService::class)
            ->report($actor, today()->toDateString(), today()->toDateString());
        $k = $r['kpis'];

        $this->assertSame(2, $k['attendances']);
        $this->assertSame(1, $k['new']);
        $this->assertSame(1, $k['revisit']);
        $this->assertSame(1, $k['consults']);
        $this->assertSame(400.0, $k['net_billed']);
        $this->assertSame(250.0, $k['collected']);
        $this->assertSame(150.0, $k['receivables']);    // 400 − 250 paid
        $this->assertSame(1, collect($r['leaderboards']['doctors'])->firstWhere('doctor', 'Dr Alpha')['consults']);
        $this->assertSame('A00', $r['leaderboards']['diagnoses'][0]['code']);
    }

    public function test_alerts_surface_only_live_signals(): void
    {
        $actor = $this->makeUser(['B14.11' => ['view']], $this->store);
        TenantContext::set($this->company->id, $this->branch->id);

        // Nothing seeded → all-clear (counts all zero).
        $r = app(ManagementDashboardService::class)
            ->report($actor, today()->toDateString(), today()->toDateString());
        $this->assertSame(0, collect($r['alerts'])->sum('count'));

        $this->seedSignal();
        $r = app(ManagementDashboardService::class)
            ->report($actor, today()->toDateString(), today()->toDateString());
        $alerts = collect($r['alerts'])->keyBy('key');

        $this->assertSame(1, $alerts['notifiable']['count']);
        $this->assertSame(1, $alerts['expiry']['count']);       // the ≤30d batch
        $this->assertSame(1, $alerts['backlog']['count']);      // the 30h-old open item
    }

    public function test_stale_unsigned_encounter_alert(): void
    {
        $actor = $this->makeUser(['B14.11' => ['view']], $this->store);
        TenantContext::set($this->company->id, $this->branch->id);

        $p = $this->makePatient();
        $v = $this->makeVisit($p, now()->subDays(2)->format('Y-m-d').' 09:00:00');
        Encounter::factory()->create([
            'visit_id' => $v->id,
            'started_at' => now()->subDays(2), 'ended_at' => null,
        ]);

        $r = app(ManagementDashboardService::class)
            ->report($actor, today()->toDateString(), today()->toDateString());
        $this->assertSame(1, collect($r['alerts'])->firstWhere('key', 'unsigned')['count']);
    }

    public function test_charts_carry_the_window_series(): void
    {
        $this->seedSignal();
        $actor = $this->makeUser(['B14.11' => ['view']], $this->store);
        TenantContext::set($this->company->id, $this->branch->id);

        $r = app(ManagementDashboardService::class)
            ->report($actor, today()->toDateString(), today()->toDateString());

        $att = collect($r['charts']['attendance'])->firstWhere('date', today()->toDateString());
        $this->assertSame(2, $att['total']);
        $rev = collect($r['charts']['revenue'])->firstWhere('date', today()->toDateString());
        $this->assertSame(400.0, $rev['billed']);
        $this->assertSame(250.0, $rev['collected']);
    }
}
