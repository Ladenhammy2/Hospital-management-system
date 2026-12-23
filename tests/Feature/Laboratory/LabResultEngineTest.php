<?php

namespace Tests\Feature\Laboratory;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Gender;
use App\Models\LabCriticalAlert;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabReferenceRange;
use App\Models\LabResult;
use App\Models\LabResultValue;
use App\Models\LabSample;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\LabSampleService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B6.5–B6.7 — the result engine: parameter-grid entry with C-4
 *  range resolution (most-specific wins: test override > gendered >
 *  age-banded > generic) + D-8 ref-range snapshots, auto-raised
 *  critical alerts, second-signature validation (SoD), versioned
 *  amendments (C-5), and the C-6 release gate — nothing reaches the
 *  chart or the printer before released_at. */
class LabResultEngineTest extends TestCase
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

    /** A colleague on the SAME bench — branch scope hides other lanes,
     *  so the SoD second-signature has to come from here. */
    protected function colleague(User $like): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $like->company_id, 'branch_id' => $like->branch_id])->save();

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

    protected function consulting(User $user, array $patientOver = []): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            Patient::factory()->create(array_merge([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ], $patientOver)), null, 'walk_in', 'test complaint', $user);

        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        return $visit->fresh();
    }

    /** An order whose item is already `received` at the bench —
     *  drives collect+receive through the real Phase-1 service. */
    protected function receivedItem(User $user, array $testOver = []): LabOrderItem
    {
        $visit = $this->consulting($user);
        $test = LabTest::factory()->create(array_merge(
            ['company_id' => $user->company_id], $testOver));

        TenantContext::set($user->company_id, $user->branch_id);
        $order = LabOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'ordered_by' => $user->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
        $item = LabOrderItem::factory()->create([
            'lab_order_id' => $order->id,
            'lab_test_id' => $test->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        $svc = app(LabSampleService::class);
        $sample = $svc->collect($order, [$item->id], $user, []);
        $svc->receive($sample, $user);

        return $item->fresh();
    }

    /** Map a parameter onto the test (the A6.4 grid definition). */
    protected function mapParam(LabTest $test, array $over = []): LabTestParameter
    {
        $p = LabTestParameter::factory()->create($over);
        $test->parameters()->attach($p->id, ['display_order' => $over['display_order'] ?? 1]);

        return $p;
    }

    public function test_guests_redirect_to_login(): void
    {
        $this->get('/laboratory/results')->assertRedirect('/login');
        $this->get('/laboratory/validation')->assertRedirect('/login');
        $this->get('/laboratory/reports')->assertRedirect('/login');
        $this->post('/laboratory/results/items/1', [])->assertRedirect('/login');
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $result = LabResult::factory()->create([
            'lab_order_item_id' => $item->id,
            'entered_by' => $user->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->get('/laboratory/results')->assertForbidden();
        $this->actingAs($user)->get("/laboratory/results/items/{$item->id}/enter")->assertForbidden();
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", ['values' => []])->assertForbidden();
        $this->actingAs($user)->get('/laboratory/validation')->assertForbidden();
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/verify")->assertForbidden();
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/amend", [])->assertForbidden();
        $this->actingAs($user)->get('/laboratory/reports')->assertForbidden();
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/release")->assertForbidden();
        $this->actingAs($user)->get("/laboratory/results/{$result->id}/print")->assertForbidden();

        foreach (['B6.5', 'B6.6', 'B6.7'] as $key) {
            $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => $key]);
        }
    }

    public function test_entry_creates_preliminary_typed_values_and_flips_item(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['view', 'create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $item = $this->receivedItem($user);

        $num = $this->mapParam($item->test, [
            'name' => 'Haemoglobin', 'value_type' => 'numeric', 'company_id' => $user->company_id,
            'unit_of_measure_id' => \App\Models\UnitOfMeasure::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $sel = $this->mapParam($item->test, [
            'name' => 'Blood film', 'value_type' => 'select', 'options' => 'Normal;Abnormal',
            'company_id' => $user->company_id, 'display_order' => 2,
        ]);
        $txt = $this->mapParam($item->test, [
            'name' => 'Comment', 'value_type' => 'text', 'company_id' => $user->company_id,
            'display_order' => 3,
        ]);

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [
                ['parameter_id' => $num->id, 'value' => '13.5'],
                ['parameter_id' => $sel->id, 'value' => 'Normal'],
                ['parameter_id' => $txt->id, 'value' => ''],
            ],
            'notes' => 'looks clean',
        ])->assertRedirect('/laboratory/results');

        $result = LabResult::sole();
        $this->assertSame('preliminary', $result->status);
        $this->assertSame(1, $result->version);
        $this->assertSame($user->id, $result->entered_by);
        $this->assertSame('looks clean', $result->notes);
        $this->assertSame('resulted', $item->fresh()->status);

        $values = $result->values;
        $this->assertCount(2, $values);   // the empty text row is skipped
        $hb = $values->firstWhere('lab_test_parameter_id', $num->id);
        $this->assertSame('13.5', $hb->value);
        $this->assertEquals(13.5, (float) $hb->value_numeric);
        $this->assertNotNull($hb->unit_name);
        $this->assertSame('normal', $hb->flag);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B6.5', 'record_type' => LabResult::class,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.5', 'record_type' => LabOrderItem::class,
        ]);
    }

    public function test_range_resolution_is_most_specific_and_snapshotted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);

        $male = Gender::factory()->create(['company_id' => $user->company_id, 'code' => 'M', 'name' => 'Male']);
        $female = Gender::factory()->create(['company_id' => $user->company_id, 'code' => 'F', 'name' => 'Female']);

        // A 36-year-old FEMALE patient → the female band applies.
        $item = $this->receivedItem($user, []);
        $item->order->encounter->visit->patient->update([
            'dob' => now()->subYears(36), 'gender_id' => $female->id,
        ]);

        $param = $this->mapParam($item->test, [
            'name' => 'Hb', 'value_type' => 'numeric', 'company_id' => $user->company_id,
        ]);

        $mkRange = fn ($over) => LabReferenceRange::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'lab_test_parameter_id' => $param->id,
            'active' => true,
        ], $over));

        $mkRange(['low' => 13, 'high' => 17, 'gender_id' => $male->id]);                      // male — no match
        $mkRange(['low' => 12, 'high' => 15, 'gender_id' => $female->id]);                    // female — wins
        $mkRange(['low' => 10, 'high' => 20]);                                              // generic — loses

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $param->id, 'value' => '11.5']],
        ])->assertRedirect();

        $v = LabResult::sole()->values->sole();
        $this->assertSame('low', $v->flag);                    // 11.5 < 12 (female band)
        $this->assertStringContainsString('12', $v->ref_range_used);  // D-8 snapshot text
    }

    public function test_critical_value_raises_an_alert_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $item = $this->receivedItem($user);

        $param = $this->mapParam($item->test, [
            'value_type' => 'numeric', 'company_id' => $user->company_id,
        ]);
        LabReferenceRange::factory()->create([
            'company_id' => $user->company_id,
            'lab_test_parameter_id' => $param->id,
            'low' => 4, 'high' => 11, 'critical_low' => 2, 'critical_high' => 25,
            'active' => true,
        ]);

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $param->id, 'value' => '30']],
        ])->assertRedirect();

        $v = LabResult::sole()->values->sole();
        $this->assertSame('critical_high', $v->flag);

        $alert = LabCriticalAlert::sole();
        $this->assertSame($v->id, $alert->lab_result_value_id);
        $this->assertSame($item->id, $alert->lab_order_item_id);
        $this->assertNull($alert->acknowledged_at);   // open — cannot be silently dismissed
    }

    public function test_entry_type_checks(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $item = $this->receivedItem($user);

        $num = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);
        $sel = $this->mapParam($item->test, [
            'value_type' => 'select', 'options' => 'Seen;Not seen',
            'company_id' => $user->company_id, 'display_order' => 2,
        ]);
        $foreignParam = LabTestParameter::factory()->create(['company_id' => $user->company_id]); // unmapped

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $num->id, 'value' => 'abc']],
        ])->assertSessionHasErrors('values.0.value');

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $sel->id, 'value' => 'maybe']],
        ])->assertSessionHasErrors('values.0.value');

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $foreignParam->id, 'value' => '5']],
        ])->assertSessionHasErrors('values.0.parameter_id');

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $num->id, 'value' => '']],
        ])->assertSessionHasErrors('values');

        $this->assertSame(0, LabResult::count());
    }

    public function test_entry_requires_received_item(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $visit = $this->consulting($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $test = LabTest::factory()->create(['company_id' => $user->company_id]);
        $order = LabOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id, 'ordered_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $item = LabOrderItem::factory()->create([
            'lab_order_id' => $order->id, 'lab_test_id' => $test->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $p = $this->mapParam($test, ['company_id' => $user->company_id]);

        // Still `ordered` — nothing to result against.
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => '5']],
        ])->assertSessionHasErrors('values');
    }

    public function test_draft_reentry_rules(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['view', 'create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $item = $this->receivedItem($user);
        $p = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);

        $post = fn ($u, $val) => $this->actingAs($u)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => $val]],
        ]);

        $post($user, '12.0')->assertRedirect();
        $result = LabResult::sole();
        $this->assertSame(1, $result->values->count());

        // The author rewrites the draft in place — same version.
        $post($user, '12.4')->assertRedirect();
        $this->assertSame(1, LabResult::count());
        $this->assertSame('12.4', $result->fresh()->values->sole()->value);

        // A colleague cannot touch the author's draft.
        $colleague = $this->colleague($user);
        $this->grant($colleague, ['B6.5' => ['create']]);
        $post($colleague, '99.9')->assertSessionHasErrors('values');
        $this->assertSame('12.4', $result->fresh()->values->sole()->value);
    }

    public function test_verify_requires_second_signature(): void
    {
        $user = $this->makeUser();
        $validator = $this->colleague($user);
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit'], 'B6.6' => ['view', 'approve']]);
        $this->grant($validator, ['B6.6' => ['approve']]);

        $item = $this->receivedItem($user);
        $p = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => '12.0']],
        ])->assertRedirect();
        $result = LabResult::sole();

        // SoD — the entrant cannot verify their own work.
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/verify")
            ->assertSessionHasErrors('result');
        $this->assertSame('preliminary', $result->fresh()->status);
        $this->assertSame('resulted', $item->fresh()->status);

        // Second signature lands.
        $this->actingAs($validator)->post("/laboratory/results/{$result->id}/verify")
            ->assertRedirect();
        $result->refresh();
        $this->assertSame('final', $result->status);
        $this->assertSame($validator->id, $result->validated_by);
        $this->assertSame('verified', $item->fresh()->status);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.6', 'record_type' => LabResult::class,
        ]);

        // Re-verify refused.
        $this->actingAs($validator)->post("/laboratory/results/{$result->id}/verify")
            ->assertSessionHasErrors('result');
    }

    public function test_self_validation_is_unlocked_by_the_override_grant(): void
    {
        $user = $this->makeUser();
        $role = $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit'], 'B6.6' => ['approve']]);

        $item = $this->receivedItem($user);
        $p = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => '12.0']],
        ])->assertRedirect();
        $result = LabResult::sole();

        // Without the override — refused (SoD is the default).
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/verify")
            ->assertSessionHasErrors('result');
        $this->assertSame('preliminary', $result->fresh()->status);

        // Grant B6.6S approve on the same role — self-validation opens.
        RolePermission::create([
            'role_id' => $role->id, 'page_key' => 'B6.6S',
            'can_view' => false, 'can_create' => false, 'can_edit' => false,
            'can_void' => false, 'can_approve' => true, 'can_export' => false,
        ]);
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/verify")
            ->assertRedirect();
        $result->refresh();
        $this->assertSame('final', $result->status);
        $this->assertSame($user->id, $result->validated_by);
        $this->assertSame('verified', $item->fresh()->status);
    }

    public function test_amend_writes_a_new_version_with_reason(): void
    {
        $user = $this->makeUser();
        $validator = $this->colleague($user);
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit'], 'B6.6' => ['approve']]);
        $this->grant($validator, ['B6.6' => ['view', 'approve', 'edit']]);

        $item = $this->receivedItem($user);
        $p = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => '12.0']],
        ])->assertRedirect();
        $v1 = LabResult::sole();
        $this->actingAs($validator)->post("/laboratory/results/{$v1->id}/verify")->assertRedirect();

        // Reason is mandatory.
        $this->actingAs($validator)->post("/laboratory/results/{$v1->id}/amend", [
            'values' => [['parameter_id' => $p->id, 'value' => '9.8']],
        ])->assertSessionHasErrors('reason');

        $this->actingAs($validator)->post("/laboratory/results/{$v1->id}/amend", [
            'reason' => 'Diluted sample — rerun gives corrected value',
            'values' => [['parameter_id' => $p->id, 'value' => '9.8']],
        ])->assertRedirect('/laboratory/validation');

        $this->assertSame(2, LabResult::count());
        $v1->refresh();
        $this->assertSame('amended', $v1->status);         // preserved, never overwritten
        $this->assertSame('12.0', $v1->values->sole()->value);

        $v2 = LabResult::where('version', 2)->sole();
        $this->assertSame($v1->id, $v2->amends_id);
        $this->assertSame('preliminary', $v2->status);
        $this->assertSame($validator->id, $v2->entered_by);
        $this->assertSame('9.8', $v2->values->sole()->value);
        $this->assertSame('resulted', $item->fresh()->status);

        // v2 runs the chain again — the amender can't self-validate.
        $this->actingAs($validator)->post("/laboratory/results/{$v2->id}/verify")
            ->assertSessionHasErrors('result');
        // …but the original entrant can (they didn't enter v2).
        $this->actingAs($user)->post("/laboratory/results/{$v2->id}/verify")->assertRedirect();
        $this->assertSame('verified', $item->fresh()->status);
    }

    public function test_release_gate_and_report(): void
    {
        $user = $this->makeUser();
        $validator = $this->colleague($user);
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit'],
            'B6.6' => ['view', 'approve'], 'B6.7' => ['view', 'edit']]);
        $this->grant($validator, ['B6.6' => ['approve']]);

        $item = $this->receivedItem($user);
        $p = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => '12.0']],
        ])->assertRedirect();
        $result = LabResult::sole();

        // Preliminary can't release or print.
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/release")
            ->assertSessionHasErrors('result');
        $this->actingAs($user)->get("/laboratory/results/{$result->id}/print")
            ->assertNotFound();

        $this->actingAs($validator)->post("/laboratory/results/{$result->id}/verify")->assertRedirect();

        $this->actingAs($user)->post("/laboratory/results/{$result->id}/release")->assertRedirect();
        $result->refresh();
        $this->assertSame($user->id, $result->released_by);
        $this->assertNotNull($result->released_at);

        // Double release refused.
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/release")
            ->assertSessionHasErrors('result');

        // The report renders with the snapshot set.
        $this->actingAs($user)->get("/laboratory/results/{$result->id}/print")
            ->assertInertia(fn ($page) => $page
                ->component('Laboratory/ResultReport')
                ->has('values', 1)
                ->where('report.released_by', $user->name));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.7', 'record_type' => LabResult::class,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B6.7', 'record_type' => LabResult::class,
        ]);
    }

    public function test_chart_sees_only_released_results(): void
    {
        $user = $this->makeUser();
        $validator = $this->colleague($user);
        $this->grant($user, ['B5.2' => ['view'], 'B6.5' => ['create'], 'B6.2' => ['edit'],
            'B6.3' => ['edit'], 'B6.6' => ['approve'], 'B6.7' => ['edit']]);
        $this->grant($validator, ['B6.6' => ['approve']]);

        $item = $this->receivedItem($user);
        $visit = $item->order->encounter->visit;
        $p = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => '12.0']],
        ])->assertRedirect();
        $result = LabResult::sole();

        // Verified but unreleased — the chart still sees nothing.
        $this->actingAs($validator)->post("/laboratory/results/{$result->id}/verify")->assertRedirect();
        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.lab_orders.0.items.0.result', null));

        // Released — the chart sees the values.
        $this->actingAs($user)->post("/laboratory/results/{$result->id}/release")->assertRedirect();
        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.lab_orders.0.items.0.result.version', 1)
                ->where('encounter.lab_orders.0.items.0.result.values.0.value', '12.0'));
    }

    public function test_cross_tenant_rows_are_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['view', 'create'], 'B6.6' => ['view', 'approve', 'edit'],
            'B6.7' => ['view', 'edit']]);

        // A foreign-branch bench: item + result the scope hides.
        $other = $this->makeUser();
        $this->grant($other, ['B6.2' => ['edit'], 'B6.3' => ['edit'], 'B6.5' => ['create']]);
        $foreignItem = $this->receivedItem($other);
        $fp = $this->mapParam($foreignItem->test, ['value_type' => 'numeric', 'company_id' => $other->company_id]);

        $this->actingAs($other)->post("/laboratory/results/items/{$foreignItem->id}", [
            'values' => [['parameter_id' => $fp->id, 'value' => '9']],
        ])->assertRedirect();
        $foreignResult = LabResult::sole();

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->get("/laboratory/results/items/{$foreignItem->id}/enter")->assertNotFound();
        $this->actingAs($user)->post("/laboratory/results/items/{$foreignItem->id}", [
            'values' => [['parameter_id' => $fp->id, 'value' => '9']],
        ])->assertNotFound();
        $this->actingAs($user)->post("/laboratory/results/{$foreignResult->id}/verify")->assertNotFound();
        $this->actingAs($user)->post("/laboratory/results/{$foreignResult->id}/release")->assertNotFound();
        $this->actingAs($user)->get("/laboratory/results/{$foreignResult->id}/print")->assertNotFound();
        $this->actingAs($user)->get("/laboratory/results/{$foreignResult->id}/amend")->assertNotFound();
    }

    public function test_entry_queue_and_validation_queue_props(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['view', 'create'], 'B6.6' => ['view'],
            'B6.2' => ['edit'], 'B6.3' => ['edit']]);

        $item = $this->receivedItem($user);
        $p = $this->mapParam($item->test, ['value_type' => 'numeric', 'company_id' => $user->company_id]);

        $this->actingAs($user)->get('/laboratory/results')
            ->assertInertia(fn ($page) => $page
                ->component('Laboratory/ResultEntry')
                ->has('queue', 1)
                ->where('queue.0.status', 'received'));

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => '12']],
        ])->assertRedirect();

        $this->actingAs($user)->get('/laboratory/validation')
            ->assertInertia(fn ($page) => $page
                ->component('Laboratory/Validation')
                ->has('pending', 1)
                ->where('pending.0.entered_by', $user->name)
                ->where('stats.pending', 1)
                ->where('stats.mine', 1));
    }

    /** C-4 — a draft rewrite must never destroy the alert a critical
     *  value raised: the row is updated in place, and the alert
     *  keeps its target + raise-time snapshot. */
    public function test_draft_rewrite_upserts_values_and_keeps_critical_alert(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $item = $this->receivedItem($user);

        $p1 = $this->mapParam($item->test, ['name' => 'WBC', 'value_type' => 'numeric', 'company_id' => $user->company_id]);
        $p2 = $this->mapParam($item->test, ['name' => 'Platelets', 'value_type' => 'numeric', 'company_id' => $user->company_id, 'display_order' => 2]);
        LabReferenceRange::factory()->create([
            'company_id' => $user->company_id, 'lab_test_parameter_id' => $p1->id,
            'low' => 4, 'high' => 11, 'critical_low' => 2, 'critical_high' => 30, 'active' => true,
        ]);

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [
                ['parameter_id' => $p1->id, 'value' => '1.5'],
                ['parameter_id' => $p2->id, 'value' => '280'],
            ],
        ])->assertRedirect();

        $result = LabResult::sole();
        $wbc = $result->values()->where('lab_test_parameter_id', $p1->id)->sole();
        $this->assertSame('critical_low', $wbc->flag);
        $alert = LabCriticalAlert::sole();
        $this->assertSame($wbc->id, $alert->lab_result_value_id);
        // D-8 snapshot — the alert records what was measured.
        $this->assertSame('WBC', $alert->parameter_name);
        $this->assertSame('1.5', $alert->result_value);
        $this->assertSame('critical_low', $alert->flag);

        // Re-enter the draft: WBC corrected to normal, platelets kept.
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [
                ['parameter_id' => $p1->id, 'value' => '6.0'],
                ['parameter_id' => $p2->id, 'value' => '290'],
            ],
        ])->assertRedirect();

        $this->assertSame(1, LabResult::count());        // same draft, not a new result
        $wbc->refresh();
        $this->assertSame('6.0', $wbc->value);           // updated in place — same row
        $this->assertSame('normal', $wbc->flag);
        $this->assertNull($wbc->deleted_at);

        // The alert row survives — still open, still pointing at the row.
        $this->assertSame(1, LabCriticalAlert::count());
        $this->assertSame($wbc->id, $alert->fresh()->lab_result_value_id);
        $this->assertNull($alert->fresh()->acknowledged_at);

        // U-1 — the rewrite's audit carries the values it replaced.
        $audit = AuditEntry::where('record_type', LabResult::class)
            ->where('action', 'update')->latest('id')->sole();
        $this->assertSame('1.5', collect($audit->old_values['values'])
            ->firstWhere('parameter', 'WBC')['value']);
        $this->assertSame('6.0', collect($audit->new_values['values'])
            ->firstWhere('parameter', 'WBC')['value']);
    }

    /** A parameter dropped from the draft soft-deletes its row —
     *  the alert it raised keeps a live FK target. */
    public function test_draft_rewrite_soft_deletes_dropped_parameter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['create'], 'B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $item = $this->receivedItem($user);

        $p1 = $this->mapParam($item->test, ['name' => 'WBC', 'value_type' => 'numeric', 'company_id' => $user->company_id]);
        $p2 = $this->mapParam($item->test, ['name' => 'Platelets', 'value_type' => 'numeric', 'company_id' => $user->company_id, 'display_order' => 2]);
        LabReferenceRange::factory()->create([
            'company_id' => $user->company_id, 'lab_test_parameter_id' => $p1->id,
            'low' => 4, 'high' => 11, 'critical_low' => 2, 'active' => true,
        ]);

        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [
                ['parameter_id' => $p1->id, 'value' => '1.5'],
                ['parameter_id' => $p2->id, 'value' => '280'],
            ],
        ])->assertRedirect();
        $wbcId = LabResultValue::where('lab_test_parameter_id', $p1->id)->value('id');

        // Drop WBC from the draft.
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p2->id, 'value' => '291']],
        ])->assertRedirect();

        $wbc = LabResultValue::withTrashed()->find($wbcId);
        $this->assertNotNull($wbc->deleted_at);          // soft, not destroyed
        $this->assertSame(1, LabResult::sole()->values()->count());   // live rows only
        $this->assertSame(1, LabCriticalAlert::count()); // alert preserved

        // Third rewrite re-adds WBC — the soft row is restored, not duplicated.
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [
                ['parameter_id' => $p1->id, 'value' => '5.5'],
                ['parameter_id' => $p2->id, 'value' => '291'],
            ],
        ])->assertRedirect();

        $wbc->refresh();
        $this->assertNull($wbc->deleted_at);
        $this->assertSame('5.5', $wbc->value);
        $this->assertSame(2, LabResult::sole()->values()->count());
        $this->assertSame(1, LabCriticalAlert::count()); // no double-raise
    }

    /** V-9 backstop — the unique index makes a duplicated version
     *  fail at the DB level, never fork the C-5 chain. */
    public function test_result_versions_are_unique_per_item(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $item = $this->receivedItem($user);

        LabResult::factory()->create([
            'lab_order_item_id' => $item->id, 'version' => 1,
            'entered_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->expectException(QueryException::class);
        LabResult::factory()->create([
            'lab_order_item_id' => $item->id, 'version' => 1,
            'entered_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    public function test_released_and_verified_lanes_take_a_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.5' => ['view'], 'B6.6' => ['view'], 'B6.7' => ['view']]);

        $released = function ($validatedAt, $releasedAt) use ($user) {
            $item = $this->receivedItem($user);

            TenantContext::set($user->company_id, $user->branch_id);

            return LabResult::factory()->create([
                'lab_order_item_id' => $item->id,
                'status' => 'final',
                'entered_by' => $user->id,
                'validated_by' => $user->id, 'validated_at' => $validatedAt,
                'released_by' => $user->id, 'released_at' => $releasedAt,
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]);
        };
        $released(now()->subDays(6), now()->subDays(5));
        $recent = $released(now(), now());

        // No range — the lanes show their latest rows.
        $this->actingAs($user)->get('/laboratory/results')
            ->assertInertia(fn ($page) => $page->has('recentReleased', 2));
        $this->actingAs($user)->get('/laboratory/validation')
            ->assertInertia(fn ($page) => $page->has('verified', 2));
        $this->actingAs($user)->get('/laboratory/reports')
            ->assertInertia(fn ($page) => $page->has('released', 2));

        // A picked window bounds each dated lane by its own date —
        // released_at on results/reports, validated_at on validation.
        $range = '?from='.now()->subDays(3)->toDateString().'&to='.now()->toDateString();

        $this->actingAs($user)->get('/laboratory/results'.$range)
            ->assertInertia(fn ($page) => $page
                ->has('recentReleased', 1)
                ->where('recentReleased.0.id', $recent->id));
        $this->actingAs($user)->get('/laboratory/validation'.$range)
            ->assertInertia(fn ($page) => $page
                ->has('verified', 1)
                ->where('verified.0.id', $recent->id));
        $this->actingAs($user)->get('/laboratory/reports'.$range)
            ->assertInertia(fn ($page) => $page
                ->has('released', 1)
                ->where('released.0.id', $recent->id)
                ->where('filters.from', now()->subDays(3)->toDateString()));
    }
}
