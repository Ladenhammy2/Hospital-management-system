<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\PatientFlowsheet;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalReading;
use App\Models\VitalSignType;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.14 — flowsheets: growth/ANC/chronic frames over vital readings.
 *  One active per patient+kind (D-9); readings ride the B4.1 vitals
 *  contract (live visit only) via vital_readings.flowsheet_id; ANC
 *  anchors derive gestation + contact schedule; closing is terminal. */
class FlowsheetTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B5.14'): Role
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

    protected function patient(User $user): Patient
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    protected function liveVisit(Patient $patient, User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $visit = app(VisitService::class)->checkInWalkIn($patient, null, 'walk_in', null, $user);
        $token = $this->callAtReception($visit, $user);
        app(VisitService::class)->call($token, $user);
        app(VisitService::class)->start($token, $user);

        return $visit->fresh();
    }

    protected function type(User $user, string $code, string $kind = 'number', array $overrides = []): VitalSignType
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return VitalSignType::factory()->create(array_merge([
            'company_id' => $user->company_id, 'code' => $code, 'value_kind' => $kind, 'active' => true,
        ], $overrides));
    }

    public function test_guest_redirected(): void
    {
        $patient = Patient::factory()->create();
        $this->get("/patients/{$patient->id}/flowsheets")->assertRedirect('/login');
    }

    public function test_denied_without_caps(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);

        $this->actingAs($user)->get("/patients/{$patient->id}/flowsheets")->assertForbidden();
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", ['kind' => 'growth'])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.14']);
        $this->assertSame(0, PatientFlowsheet::count());
    }

    public function test_open_creates_active_flowsheet_and_second_same_kind_is_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create']);
        $patient = $this->patient($user);

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", [
            'kind' => 'growth',
        ])->assertRedirect();

        $fs = PatientFlowsheet::sole();
        $this->assertSame('growth', $fs->kind);
        $this->assertSame('active', $fs->status);
        $this->assertSame($user->id, $fs->opened_by);

        // D-9 — one active per patient+kind.
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", [
            'kind' => 'growth',
        ])->assertSessionHasErrors(['kind']);
        $this->assertSame(1, PatientFlowsheet::count());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.14', 'record_type' => PatientFlowsheet::class,
        ]);
    }

    public function test_anc_requires_lmp_and_derives_edd(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create']);
        $patient = $this->patient($user);

        // No LMP → refused.
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", [
            'kind' => 'anc', 'gravida' => 2,
        ])->assertSessionHasErrors(['lmp']);

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", [
            'kind' => 'anc', 'lmp' => '2025-10-01', 'gravida' => 2, 'para' => 1,
        ])->assertRedirect();

        $fs = PatientFlowsheet::sole();
        $this->assertSame('2025-10-01', $fs->meta['lmp']);
        // EDD derived = LMP + 280d.
        $this->assertSame('2026-07-08', $fs->meta['edd']);
        $this->assertSame('2', (string) $fs->meta['gravida']);
    }

    public function test_record_joins_readings_and_matrix_grids_them(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create', 'view']);
        $patient = $this->patient($user);
        $visit = $this->liveVisit($patient, $user);
        $weight = $this->type($user, 'weight', 'number', ['name' => 'Weight', 'unit' => 'kg']);
        $this->type($user, 'height', 'number', ['name' => 'Height', 'unit' => 'cm']);

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", ['kind' => 'growth'])
            ->assertRedirect();
        $fs = PatientFlowsheet::sole();

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets/{$fs->id}/record", [
            'readings' => [
                ['type_id' => $weight->id, 'value' => '7.2'],
            ],
            'note' => 'well-child visit',
        ])->assertRedirect();

        $reading = VitalReading::sole();
        $this->assertSame($fs->id, $reading->flowsheet_id);
        $this->assertSame($visit->id, $reading->visit_id); // rides the live visit

        $this->actingAs($user)->get("/patients/{$patient->id}/flowsheets/{$fs->id}")
            ->assertOk()->assertInertia(fn ($page) => $page
                ->component('Patients/FlowsheetShow')
                ->has('columns', 1)
                ->has('types', 2)
                ->where("cells.{$weight->id}.{$reading->id}.display", '7.2'));
    }

    public function test_record_requires_live_visit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create', 'view']);
        $patient = $this->patient($user); // no visit at all
        $weight = $this->type($user, 'weight');

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", ['kind' => 'growth']);
        $fs = PatientFlowsheet::sole();

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets/{$fs->id}/record", [
            'readings' => [['type_id' => $weight->id, 'value' => '7.2']],
        ])->assertSessionHasErrors(['visit']);

        $this->assertSame(0, VitalReading::count());
    }

    public function test_closed_flowsheet_refuses_record_and_close_is_terminal(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create', 'edit']);
        $patient = $this->patient($user);
        $this->liveVisit($patient, $user);
        $weight = $this->type($user, 'weight');

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", ['kind' => 'chronic']);
        $fs = PatientFlowsheet::sole();

        // Reason required (F-4).
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets/{$fs->id}/close", ['reason' => ''])
            ->assertSessionHasErrors(['reason']);

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets/{$fs->id}/close", [
            'reason' => 'condition resolved',
        ])->assertRedirect();

        $fs->refresh();
        $this->assertSame('closed', $fs->status);
        $this->assertSame('condition resolved', $fs->close_reason);

        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets/{$fs->id}/record", [
            'readings' => [['type_id' => $weight->id, 'value' => '70']],
        ])->assertSessionHasErrors(['flowsheet']);

        // A new flowsheet of the same kind may now open.
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", ['kind' => 'chronic'])
            ->assertRedirect();
        $this->assertSame(2, PatientFlowsheet::count());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.14', 'record_type' => PatientFlowsheet::class,
        ]);
    }

    public function test_flowsheet_from_another_patient_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        TenantContext::set($user->company_id, $user->branch_id);

        $a = $this->patient($user);
        $b = $this->patient($user);

        $fs = PatientFlowsheet::create([
            'patient_id' => $b->id, 'kind' => 'growth', 'status' => 'active',
        ]);

        // Bound to another patient — 404, not scoped redirect (S-7).
        $this->actingAs($user)->get("/patients/{$a->id}/flowsheets/{$fs->id}")->assertNotFound();
    }

    public function test_foreign_tenant_patient_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        TenantContext::set($user->company_id, $user->branch_id);

        $other = Company::factory()->create();
        $patient = Patient::factory()->create([
            'company_id' => $other->id,
            'branch_id' => Branch::factory()->create(['company_id' => $other->id])->id,
        ]);

        $this->actingAs($user)->get("/patients/{$patient->id}/flowsheets")->assertNotFound();
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", ['kind' => 'growth'])->assertNotFound();
    }

    public function test_anc_anchors_expose_gestation_and_contacts(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create', 'view']);
        $patient = $this->patient($user);
        $this->liveVisit($patient, $user);
        $fundal = $this->type($user, 'fundal', 'number', ['name' => 'Fundal Height']);

        $lmp = now()->subWeeks(21)->toDateString();
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets", [
            'kind' => 'anc', 'lmp' => $lmp,
        ])->assertRedirect();
        $fs = PatientFlowsheet::sole();

        // A reading inside the week-20 contact window marks it covered.
        $this->actingAs($user)->post("/patients/{$patient->id}/flowsheets/{$fs->id}/record", [
            'readings' => [['type_id' => $fundal->id, 'value' => '20']],
        ])->assertRedirect();

        $this->actingAs($user)->get("/patients/{$patient->id}/flowsheets/{$fs->id}")
            ->assertOk()->assertInertia(fn ($page) => $page
                ->where('anchors.gestation_weeks', 21)
                ->where('anchors.lmp', $lmp)
                ->has('anchors.contacts', 8)
                ->where('anchors.contacts.1.week', 20)
                ->where('anchors.contacts.1.covered', true)
                ->where('anchors.contacts.2.covered', false));
    }
}
