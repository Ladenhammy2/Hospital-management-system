<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\QueueToken;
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

/** B4.1 — vitals capture: catalog-driven readings on an in-triage
 *  visit. Rows-per-type (vital_readings + vital_values) so custom
 *  A5.9 types need no schema change; capture requires the visit to
 *  be with the nurse; append-only clinical data, audited under B4.1. */
class VitalsCaptureTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B4.1'): Role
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

    protected function inTriageVisit(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $visit = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);

        $token = $this->callAtReception($visit, $user);
        app(VisitService::class)->call($token, $user);
        app(VisitService::class)->start($token, $user);

        return $visit->fresh();
    }

    protected function type(User $user, string $kind = 'number', array $overrides = []): VitalSignType
    {
        return VitalSignType::factory()->create(array_merge([
            'company_id' => $user->company_id, 'value_kind' => $kind,
        ], $overrides));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $visit = Visit::factory()->create();
        $this->get("/visits/{$visit->id}/vitals")->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->inTriageVisit($user);
        $type = $this->type($user);

        $this->actingAs($user)->get("/visits/{$visit->id}/vitals")->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $type->id, 'value' => '72']],
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.1']);
        $this->assertSame(0, VitalReading::count());
    }

    public function test_view_only_can_read_but_not_record(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->inTriageVisit($user);
        $type = $this->type($user);

        $this->actingAs($user)->get("/visits/{$visit->id}/vitals")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Vitals')
                ->has('types', 1)
                ->where('visit.can_record', true)
                ->where('patient.mrn', $visit->patient->mrn));

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $type->id, 'value' => '72']],
        ])->assertForbidden();
    }

    public function test_records_a_reading_set(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);
        $bp = $this->type($user, 'bp', ['name' => 'Blood Pressure', 'unit' => 'mmHg']);
        $pulse = $this->type($user, 'number', ['name' => 'Pulse', 'unit' => 'bpm']);

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [
                ['type_id' => $bp->id, 'value' => '120', 'value_2' => '80'],
                ['type_id' => $pulse->id, 'value' => '72'],
                ['type_id' => $pulse->id + 999, 'value' => ''], // unknown id + empty → filtered
            ],
            'note' => 'sitting, left arm',
        ])->assertSessionHasErrors(['readings.2.type_id']); // scoped exists rule still rejects bad ids

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [
                ['type_id' => $bp->id, 'value' => '120', 'value_2' => '80'],
                ['type_id' => $pulse->id, 'value' => '72'],
            ],
            'note' => 'sitting, left arm',
        ])->assertRedirect();

        $reading = VitalReading::sole();
        $this->assertSame($visit->id, $reading->visit_id);
        $this->assertSame($user->id, $reading->taken_by);
        $this->assertSame('sitting, left arm', $reading->note);
        $this->assertSame(2, $reading->values()->count());

        $bpValue = $reading->values()->where('vital_sign_type_id', $bp->id)->sole();
        $this->assertSame(120.0, (float) $bpValue->value);
        $this->assertSame(80.0, (float) $bpValue->value_2);
        $this->assertSame('120/80', $bp->renderValue($bpValue));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B4.1',
            'record_type' => VitalReading::class,
        ]);
    }

    public function test_record_requires_in_triage_visit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        TenantContext::set($user->company_id, $user->branch_id);
        $visit = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user); // still waiting_triage
        $type = $this->type($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $type->id, 'value' => '72']],
        ])->assertSessionHasErrors(['visit']);

        $this->assertSame(0, VitalReading::count());
    }

    public function test_record_allowed_during_consultation(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);
        $service = app(VisitService::class);

        // Drive the visit through triage → consultation.
        $service->complete($this->callAtReception($visit, $user)->fresh(), $user);
        $ct = $visit->fresh()->currentToken('consultation');
        $service->call($ct, $user);
        $service->start($ct->fresh(), $user);
        $visit->refresh();
        $this->assertEquals('in_consultation', $visit->status);

        $type = $this->type($user, 'number', ['name' => 'Pulse', 'unit' => 'bpm']);

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $type->id, 'value' => '88']],
            'note' => 're-checked during consult',
        ])->assertRedirect();

        $this->assertSame(1, VitalReading::count());
    }

    public function test_record_requires_at_least_one_filled_vital(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);
        $type = $this->type($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $type->id, 'value' => '']],
        ])->assertSessionHasErrors(['readings']);
    }

    public function test_half_entered_bp_is_an_error(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);
        $bp = $this->type($user, 'bp');

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $bp->id, 'value' => '120']],
        ])->assertSessionHasErrors(['readings']);

        $this->assertSame(0, VitalReading::count());
    }

    public function test_text_kind_records_value_text(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);
        $avpu = $this->type($user, 'text', ['name' => 'AVPU', 'unit' => null]);

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $avpu->id, 'value_text' => 'Alert']],
        ])->assertRedirect();

        $value = VitalReading::sole()->values()->sole();
        $this->assertSame('Alert', $value->value_text);
        $this->assertNull($value->value);
    }

    public function test_cross_company_type_id_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);
        $foreign = VitalSignType::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $foreign->id, 'value' => '72']],
        ])->assertSessionHasErrors(['readings.0.type_id']);
    }

    public function test_cross_branch_visit_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        // Mirrors the per-request ResolveTenantContext selection.
        TenantContext::set($user->company_id, $user->branch_id);

        $otherCompany = Company::factory()->create();
        $visit = Visit::factory()->create([
            'company_id' => $otherCompany->id,
            'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/vitals")->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [],
        ])->assertNotFound();
    }

    public function test_inactive_type_is_not_recordable(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);
        $type = $this->type($user, 'number', ['active' => false]);

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $type->id, 'value' => '72']],
        ])->assertSessionHasErrors(['readings']); // filtered as empty → "record at least one"
    }

    public function test_facility_restricted_type_is_off_grid_and_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->inTriageVisit($user);

        // Type granted ONLY to a different branch of the same company.
        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        $restricted = $this->type($user);
        $restricted->facilities()->attach($otherBranch->id);

        $open = $this->type($user); // unrestricted — available everywhere

        $this->actingAs($user)->get("/visits/{$visit->id}/vitals")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('types', 1)
                ->where('types.0.id', $open->id));

        $this->actingAs($user)->post("/visits/{$visit->id}/vitals", [
            'readings' => [['type_id' => $restricted->id, 'value' => '72']],
        ])->assertSessionHasErrors(['readings']);

        $this->assertSame(0, VitalReading::count());
    }

    public function test_master_page_renders_and_creates_type(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'A5.9');

        $this->actingAs($user)->get('/masters/vital-sign-types')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Masters/VitalSignTypes'));

        $this->actingAs($user)->post('/masters/vital-sign-types', [
            'code' => 'avpu', 'name' => 'AVPU Score', 'value_kind' => 'text',
            'unit' => null, 'active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('vital_sign_types', [
            'company_id' => $user->company_id, 'code' => 'avpu', 'value_kind' => 'text',
        ]);
    }
}
