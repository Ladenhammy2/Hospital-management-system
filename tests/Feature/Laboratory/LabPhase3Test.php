<?php

namespace Tests\Feature\Laboratory;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LabAnalyzerMessage;
use App\Models\LabCriticalAlert;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabQcRecord;
use App\Models\LabReagent;
use App\Models\LabReferenceRange;
use App\Models\LabReferral;
use App\Models\LabResult;
use App\Models\LabResultValue;
use App\Models\LabStockMovement;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ConsultationService;
use App\Services\LabAlertService;
use App\Services\LabAnalyzerService;
use App\Services\LabOrderService;
use App\Services\LabReferralService;
use App\Services\LabResultService;
use App\Services\LabSampleService;
use App\Services\LabStockService;
use App\Services\VisitService;
use App\Support\RestrictedLab;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 3 — S-8 restricted enforcement (masking + B6.R + S-10
 *  break-glass + S-12 audit hygiene), C-11 consent flags, the
 *  order-status rollup, and the four new ops pages: B6.8 alert
 *  acknowledgement, B6.9 QC, B6.10 analyzer logs, B6.11 referrals,
 *  B6.12 stock ledger. */
class LabPhase3Test extends TestCase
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

    // ── B6.8 critical alerts ──────────────────────────────────────

    public function test_alert_queue_requires_permission_and_acknowledgement_needs_a_note(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $value = LabResultValue::factory()->create([
            'value' => '1.5', 'flag' => 'critical_low',
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $alert = LabCriticalAlert::create([
            'lab_result_value_id' => $value->id,
            'flag' => 'critical_low',
            'parameter_name' => 'WBC',
            'result_value' => '1.5',
            'unit_name' => 'x10^9/L',
            'raised_at' => now(),
            'lab_order_item_id' => $item->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        // No permission → 403 + denied audits.
        $this->actingAs($user)->get('/laboratory/alerts')->assertForbidden();
        $this->actingAs($user)->post("/laboratory/alerts/{$alert->id}/acknowledge", ['note' => 'x'])
            ->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B6.8']);

        $this->grant($user, ['B6.8' => ['view', 'approve']]);
        $user = $user->fresh(); // drop the cached null primaryRole

        // Note is mandatory — C-4.
        $this->actingAs($user)->post("/laboratory/alerts/{$alert->id}/acknowledge", [])
            ->assertSessionHasErrors('note');
        $this->assertNull($alert->fresh()->acknowledged_at);

        $this->actingAs($user)->get('/laboratory/alerts')->assertOk();
        $this->actingAs($user)->post("/laboratory/alerts/{$alert->id}/acknowledge", [
            'note' => 'Dr informed at 14:30 — repeat ordered',
        ])->assertSessionHasNoErrors();

        $alert = $alert->fresh();
        $this->assertNotNull($alert->acknowledged_at);
        $this->assertEquals($user->id, $alert->acknowledged_by);
        $this->assertEquals('Dr informed at 14:30 — repeat ordered', $alert->ack_note);

        // Double-ack is refused.
        $this->actingAs($user)->post("/laboratory/alerts/{$alert->id}/acknowledge", ['note' => 'again'])
            ->assertSessionHasErrors();
    }

    public function test_critical_alerts_rollup_per_analyte_across_versions(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit'], 'B6.5' => ['view', 'create'],
            'B6.6' => ['approve', 'edit'], 'B6.6S' => ['approve'],
            'B6.7' => ['edit'], 'B6.8' => ['view', 'approve']]);
        $item = $this->receivedItem($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $p = \App\Models\LabTestParameter::factory()->create([
            'name' => 'WBC', 'value_type' => 'numeric',
            'company_id' => $user->company_id,
        ]);
        $item->test->parameters()->attach($p->id, ['display_order' => 1]);
        LabReferenceRange::factory()->create([
            'company_id' => $user->company_id,
            'lab_test_parameter_id' => $p->id,
            'low' => 4, 'high' => 11, 'critical_low' => 2, 'critical_high' => 25,
            'active' => true,
        ]);

        $svc = app(LabResultService::class);

        // v1 — one open alert for the analyte.
        $v1 = $svc->enter($item, [['parameter_id' => $p->id, 'value' => '1.5']], null, $user);
        $alert = LabCriticalAlert::sole();
        $this->assertSame(1, $alert->occurrences);
        $this->assertSame('1.5', $alert->result_value);
        $this->assertSame($p->id, $alert->lab_test_parameter_id);

        // v2 (amendment) still critical — the SAME row re-points at
        // the newest value and counts the recurrence, not a twin.
        $svc->verify($v1, $user);
        $v2 = $svc->amend($v1->fresh(), [['parameter_id' => $p->id, 'value' => '1.2']], 're-check', $user);

        $this->assertSame(1, LabCriticalAlert::count());
        $alert = $alert->fresh();
        $this->assertSame(2, $alert->occurrences);
        $this->assertSame('1.2', $alert->result_value);
        $this->assertSame($v2->values->sole()->id, $alert->lab_result_value_id);

        // Acknowledge it, then v3 critical — a NEW episode row opens
        // (the acknowledged one stays in history — C-4).
        app(LabAlertService::class)->acknowledge($alert, 'Dr paged — aware', $user);
        $svc->verify($v2, $user);
        $svc->amend($v2->fresh(), [['parameter_id' => $p->id, 'value' => '0.9']], 'repeat', $user);

        $this->assertSame(2, LabCriticalAlert::count());
        $open = LabCriticalAlert::whereNull('acknowledged_at')->sole();
        $this->assertNotSame($alert->id, $open->id);
        $this->assertSame('0.9', $open->result_value);
        $this->assertSame(1, $open->occurrences);
    }

    public function test_alert_queue_masks_restricted_values_without_br(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.8' => ['view', 'approve']]);
        $item = $this->receivedItem($user, ['restricted' => true]);

        TenantContext::set($user->company_id, $user->branch_id);
        $value = LabResultValue::factory()->create([
            'value' => '99999', 'flag' => 'critical_high',
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        LabCriticalAlert::create([
            'lab_result_value_id' => $value->id,
            'flag' => 'critical_high',
            'parameter_name' => 'HIV viral load',
            'result_value' => '99999',
            'raised_at' => now(),
            'lab_order_item_id' => $item->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        $page = $this->actingAs($user)->get('/laboratory/alerts')->assertOk();
        $open = $page->original->getData()['page']['props']['open'];
        $this->assertEquals(RestrictedLab::MASKED_PARAMETER, $open[0]['parameter']);
        $this->assertNull($open[0]['value']);
        $this->assertEquals(RestrictedLab::MASKED_NAME, $open[0]['test']);
        $this->assertTrue($open[0]['restricted']);

        // With B6.R the same queue is unmasked — add the class row.
        RolePermission::create([
            'role_id' => $user->primary_role_id, 'page_key' => 'B6.R',
            'can_view' => true, 'can_create' => false, 'can_edit' => false,
            'can_void' => false, 'can_approve' => false, 'can_export' => false,
        ]);

        $page = $this->actingAs($user->fresh())->get('/laboratory/alerts')->assertOk();
        $open = $page->original->getData()['page']['props']['open'];
        $this->assertEquals('HIV viral load', $open[0]['parameter']);
        $this->assertEquals('99999', $open[0]['value']);
    }

    // ── S-9 restricted masking + detail gate ──────────────────────

    public function test_restricted_items_mask_in_queues_and_detail_is_forbidden(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.1' => ['view', 'edit'], 'B6.2' => ['edit'], 'B6.3' => ['edit'],
            'B6.5' => ['view', 'create']]);
        $item = $this->receivedItem($user, ['restricted' => true, 'name' => 'HIV Rapid Test']);

        TenantContext::set($user->company_id, $user->branch_id);

        // The worklist shows a masked name.
        $page = $this->actingAs($user)->get('/laboratory')->assertOk();
        $this->assertStringContainsString(
            RestrictedLab::MASKED_NAME,
            json_encode($page->original->getData()['page']['props']));
        $this->assertStringNotContainsString('HIV Rapid Test',
            json_encode($page->original->getData()['page']['props']));

        // Entry queue masks too.
        $page = $this->actingAs($user)->get('/laboratory/results')->assertOk();
        $queue = $page->original->getData()['page']['props']['queue'];
        $this->assertEquals(RestrictedLab::MASKED_NAME, $queue[0]['test']);
        $this->assertNull($queue[0]['code']);
        $this->assertTrue($queue[0]['restricted']);

        // Detail is refused — and the refusal is audited.
        $this->actingAs($user)->get("/laboratory/results/items/{$item->id}/enter")
            ->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B6.5']);

        // Writes refuse too — even a posted save.
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => 1, 'value' => 'x']],
        ])->assertSessionHasErrors('values');
    }

    public function test_br_holder_sees_and_writes_restricted_normally(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.1' => ['view', 'edit'], 'B6.2' => ['edit'], 'B6.3' => ['edit'],
            'B6.5' => ['view', 'create'], 'B6.R' => ['view']]);
        $item = $this->receivedItem($user, ['restricted' => true, 'name' => 'HIV Rapid Test']);

        TenantContext::set($user->company_id, $user->branch_id);
        $p = \App\Models\LabTestParameter::factory()->create([
            'name' => 'Result', 'value_type' => 'select', 'options' => 'Reactive;Non-reactive',
            'company_id' => $user->company_id,
        ]);
        $item->test->parameters()->attach($p->id, ['display_order' => 1]);

        $page = $this->actingAs($user)->get('/laboratory/results')->assertOk();
        $queue = $page->original->getData()['page']['props']['queue'];
        $this->assertEquals('HIV Rapid Test', $queue[0]['test']);

        $this->actingAs($user)->get("/laboratory/results/items/{$item->id}/enter")->assertOk();
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => 'Non-reactive']],
        ])->assertSessionHasNoErrors();
        $this->assertEquals('resulted', $item->fresh()->status);
    }

    // ── S-9's AND — B6.R alone is not enough without the relationship ──

    public function test_br_alone_is_not_enough_without_a_care_relationship(): void
    {
        $orderer = $this->makeUser();
        $item = $this->receivedItem($orderer, ['restricted' => true, 'name' => 'HIV Rapid Test']);

        // An auditor holds the class permission but no involvement
        // in this patient's care and no lab work cap — S-9's second
        // factor keeps every surface masked for them.
        $auditor = $this->colleague($orderer);
        $this->grant($auditor, ['B6.5' => ['view'], 'B6.R' => ['view']]);
        $auditor = $auditor->fresh();

        TenantContext::set($orderer->company_id, $orderer->branch_id);
        $page = $this->actingAs($auditor)->get('/laboratory/results')->assertOk();
        $queue = $page->original->getData()['page']['props']['queue'];
        $this->assertEquals(RestrictedLab::MASKED_NAME, $queue[0]['test']);
        $this->assertNull($queue[0]['code']);
        $this->assertTrue($queue[0]['masked']);

        // Detail refuses as well — break-glass is their only door.
        $this->actingAs($auditor)->get("/laboratory/results/items/{$item->id}/enter")
            ->assertForbidden();
        $this->assertFalse(RestrictedLab::sees($item->fresh()->test, $auditor, $item->fresh()));
    }

    public function test_a_lab_work_cap_gives_the_section_relationship(): void
    {
        $orderer = $this->makeUser();
        $item = $this->receivedItem($orderer, ['restricted' => true, 'name' => 'HIV Rapid Test']);

        // A colleague holding B6.R + a bench cap has the pending order
        // for their section — the second S-9 factor — while the line
        // is still moving through the lab.
        $tech = $this->colleague($orderer);
        $this->grant($tech, ['B6.5' => ['view', 'create'], 'B6.R' => ['view']]);
        $tech = $tech->fresh();

        TenantContext::set($orderer->company_id, $orderer->branch_id);
        $page = $this->actingAs($tech)->get('/laboratory/results')->assertOk();
        $queue = $page->original->getData()['page']['props']['queue'];
        $this->assertEquals('HIV Rapid Test', $queue[0]['test']);
        $this->assertFalse($queue[0]['masked']);
        $this->actingAs($tech)->get("/laboratory/results/items/{$item->id}/enter")->assertOk();
    }

    public function test_write_gate_denies_an_unrelated_br_holder_on_a_closed_line(): void
    {
        $orderer = $this->makeUser();
        $this->grant($orderer, ['B6.2' => ['edit'], 'B6.5' => ['view', 'create'],
            'B6.6' => ['approve', 'edit'], 'B6.6S' => ['approve'],
            'B6.7' => ['edit'], 'B6.R' => ['view']]);
        $item = $this->receivedItem($orderer, ['restricted' => true, 'name' => 'HIV Rapid Test']);

        TenantContext::set($orderer->company_id, $orderer->branch_id);
        $p = \App\Models\LabTestParameter::factory()->create([
            'name' => 'Result', 'value_type' => 'select', 'options' => 'Reactive;Non-reactive',
            'company_id' => $orderer->company_id,
        ]);
        $item->test->parameters()->attach($p->id, ['display_order' => 1]);

        // Run the line to fully closed: enter → verify → release.
        $svc = app(LabResultService::class);
        $result = $svc->enter($item, [['parameter_id' => $p->id, 'value' => 'Non-reactive']], null, $orderer);
        $svc->verify($result, $orderer);
        $svc->release($result->fresh(), $orderer);
        $this->assertEquals('verified', $item->fresh()->status);

        // A colleague with B6.R + amend caps but no involvement —
        // the line is closed so no pending-order arm, and they never
        // touched it. The amend form refuses and the write is denied.
        $outsider = $this->colleague($orderer);
        $this->grant($outsider, ['B6.6' => ['view', 'edit'], 'B6.R' => ['view']]);
        $outsider = $outsider->fresh();

        $this->actingAs($outsider)->get("/laboratory/results/{$result->id}/amend")
            ->assertForbidden();
        $this->actingAs($outsider)->post("/laboratory/results/{$result->id}/amend", [
            'reason' => 'Correction needed',
            'values' => [['parameter_id' => $p->id, 'value' => 'Reactive']],
        ])->assertSessionHasErrors('result');
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B6.6']);

        // …while the ordering clinician still sees it on the chart
        // (arm: ordered_by), even though the episode is closed.
        $this->assertTrue(RestrictedLab::sees($item->fresh()->test, $orderer, $item->fresh()));
        $this->assertFalse(RestrictedLab::sees($item->fresh()->test, $outsider, $item->fresh()));
    }

    // ── S-10 break-glass ──────────────────────────────────────────

    public function test_break_glass_grants_read_only_access_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.1' => ['view', 'edit'], 'B6.2' => ['edit'], 'B6.3' => ['edit'],
            'B6.5' => ['view', 'create']]);
        $item = $this->receivedItem($user, ['restricted' => true]);

        TenantContext::set($user->company_id, $user->branch_id);

        // Bad reason → refused.
        $this->actingAs($user)->post('/laboratory/break-glass', [
            'target' => 'item', 'id' => $item->id, 'reason' => 'short',
        ])->assertSessionHasErrors('reason');
        $this->assertFalse(RestrictedLab::breakGlassAllows('item', $item->id));

        // A real reason grants the session.
        $this->actingAs($user)->post('/laboratory/break-glass', [
            'target' => 'item', 'id' => $item->id,
            'reason' => 'Critical result — covering clinician unreachable',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(RestrictedLab::breakGlassAllows('item', $item->id));

        // S-10 trail: audit + a security_alerts row for the officer.
        $this->assertDatabaseHas('audit_entries', [
            'page_key' => 'B6.R',
            'module' => 'laboratory',
        ]);
        $this->assertDatabaseHas('security_alerts', ['type' => 'break_glass']);

        // The detail page now opens — but read-only.
        $page = $this->actingAs($user)->get("/laboratory/results/items/{$item->id}/enter")->assertOk();
        $this->assertTrue($page->original->getData()['page']['props']['read_only']);

        // Writes still refuse — break-glass never edits.
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => 1, 'value' => 'x']],
        ])->assertSessionHasErrors('values');
    }

    public function test_break_glass_needs_lab_access_and_a_restricted_target(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user, ['restricted' => true]);
        $plain = $this->receivedItem($user, ['restricted' => false]);

        TenantContext::set($user->company_id, $user->branch_id);

        // No B6.1 view at all → denied.
        $this->actingAs($user)->post('/laboratory/break-glass', [
            'target' => 'item', 'id' => $item->id,
            'reason' => 'Emergency access needed now',
        ])->assertForbidden();

        $this->grant($user, ['B6.5' => ['view']]);
        $user = $user->fresh(); // drop the cached null primaryRole

        // Non-restricted target → refused (nothing to break-glass).
        $this->actingAs($user)->post('/laboratory/break-glass', [
            'target' => 'item', 'id' => $plain->id,
            'reason' => 'Emergency access needed now',
        ])->assertSessionHasErrors('id');
        $this->assertFalse(RestrictedLab::breakGlassAllows('item', $item->id));
    }

    // ── S-12 — restricted names never reach audit free-text ──────

    public function test_restricted_test_names_never_reach_audit_text(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.1' => ['view', 'edit'], 'B6.2' => ['edit'], 'B6.3' => ['edit'],
            'B6.5' => ['view', 'create'], 'B6.R' => ['view']]);
        $item = $this->receivedItem($user, ['restricted' => true, 'name' => 'HIV Rapid Test']);

        TenantContext::set($user->company_id, $user->branch_id);
        $p = \App\Models\LabTestParameter::factory()->create([
            'name' => 'Result', 'value_type' => 'select', 'options' => 'Reactive;Non-reactive',
            'company_id' => $user->company_id,
        ]);
        $item->test->parameters()->attach($p->id, ['display_order' => 1]);

        AuditEntry::query()->delete();
        $this->actingAs($user)->get("/laboratory/results/items/{$item->id}/enter")->assertOk();
        $this->actingAs($user)->post("/laboratory/results/items/{$item->id}", [
            'values' => [['parameter_id' => $p->id, 'value' => 'Reactive']],
        ]);

        $this->assertEquals(0, AuditEntry::where('reason', 'like', '%HIV Rapid%')->count());
        $this->assertEquals(0, AuditEntry::where('new_values', 'like', '%HIV Rapid%')->count());
    }

    // ── C-11 consent ──────────────────────────────────────────────

    public function test_consent_required_tests_need_the_flag_at_ordering(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['view', 'create', 'edit']]);
        $visit = $this->consulting($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $test = LabTest::factory()->create([
            'company_id' => $user->company_id,
            'consent_required' => true,
        ]);

        // Without the flag → refused.
        try {
            app(LabOrderService::class)->create($visit->currentEncounter(), $user, [
                'priority' => 'routine',
                'tests' => [['lab_test_id' => $test->id]],
            ]);
            $this->fail('consent-required order accepted without the flag');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tests', $e->errors());
        }

        // With it → ordered, flag stored.
        $order = app(LabOrderService::class)->create($visit->currentEncounter(), $user, [
            'priority' => 'routine',
            'tests' => [[
                'lab_test_id' => $test->id,
                'consent_obtained' => true,
                'consent_note' => 'verbal consent — partner present',
            ]],
        ]);
        $item = $order->items->first();
        $this->assertTrue((bool) $item->consent_obtained);
        $this->assertEquals('verbal consent — partner present', $item->consent_note);
    }

    // ── Order-status rollup ───────────────────────────────────────

    public function test_order_status_rolls_up_from_items(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $order = $item->order->fresh();

        // collected → in_progress via collect+receive.
        $this->assertEquals('in_progress', $order->status);

        // Result entered → still in_progress until validated…
        TenantContext::set($user->company_id, $user->branch_id);
        $p = \App\Models\LabTestParameter::factory()->create([
            'value_type' => 'text', 'company_id' => $user->company_id,
        ]);
        $item->test->parameters()->attach($p->id, ['display_order' => 1]);

        $svc = app(LabResultService::class);
        $result = $svc->enter($item->fresh(), [['parameter_id' => $p->id, 'value' => 'seen']], null, $user);
        $this->assertEquals('in_progress', $order->fresh()->status);

        // …validated → completed.
        $second = $this->colleague($user);
        $svc->verify($result->fresh(), $second);
        $this->assertEquals('completed', $order->fresh()->status);
    }

    // ── B6.9 QC ───────────────────────────────────────────────────

    public function test_qc_records_verdict_and_voids(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/laboratory/qc')->assertForbidden();
        $this->actingAs($user)->post('/laboratory/qc', [])->assertForbidden();

        $this->grant($user, ['B6.9' => ['view', 'create', 'void']]);
        // The first denied request cached primaryRole=null on this
        // instance — re-fetch so the new role is seen.
        $user = $user->fresh();
        $this->actingAs($user)->get('/laboratory/qc')->assertOk();

        // Numeric observed inside band → auto PASS.
        $this->actingAs($user)->post('/laboratory/qc', [
            'control_level' => 'Level 1',
            'expected_low' => 4.0, 'expected_high' => 6.0,
            'observed_value' => '5.2',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lab_qc_records', [
            'control_level' => 'Level 1', 'observed_value' => '5.2', 'passed' => true,
        ]);

        // Out of band → FAIL.
        $this->actingAs($user)->post('/laboratory/qc', [
            'control_level' => 'Level 2',
            'expected_low' => 4.0, 'expected_high' => 6.0,
            'observed_value' => '7.9',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lab_qc_records', [
            'control_level' => 'Level 2', 'passed' => false,
        ]);

        // No band + no verdict → refused.
        $this->actingAs($user)->post('/laboratory/qc', [
            'control_level' => 'Level 3', 'observed_value' => '5.0',
        ])->assertSessionHasErrors('passed');

        // Void needs a reason; keeps the row.
        $record = LabQcRecord::query()->latest('id')->first();
        $this->actingAs($user)->post("/laboratory/qc/{$record->id}/void", [])
            ->assertSessionHasErrors('reason');
        $this->actingAs($user)->post("/laboratory/qc/{$record->id}/void", [
            'reason' => 'Wrong level entered',
        ])->assertSessionHasNoErrors();
        $this->assertEquals('voided', $record->fresh()->status);
    }

    // ── B6.10 analyzer logs ──────────────────────────────────────

    public function test_analyzer_log_page_filters_and_ingest_writes_rows(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/laboratory/analyzer-logs')->assertForbidden();
        $this->grant($user, ['B6.10' => ['view']]);
        $user = $user->fresh(); // drop the cached null primaryRole

        TenantContext::set($user->company_id, $user->branch_id);
        LabAnalyzerMessage::factory()->create([
            'analyzer_name' => 'Sysmex XN-550', 'status' => 'error',
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        LabAnalyzerMessage::factory()->create([
            'analyzer_name' => 'Cobas c111', 'status' => 'applied',
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $page = $this->actingAs($user)->get('/laboratory/analyzer-logs')->assertOk();
        $this->assertCount(2, $page->original->getData()['page']['props']['messages']);

        $page = $this->actingAs($user)->get('/laboratory/analyzer-logs?status=error')->assertOk();
        $msgs = $page->original->getData()['page']['props']['messages'];
        $this->assertCount(1, $msgs);
        $this->assertEquals('Sysmex XN-550', $msgs[0]['analyzer']);

        // V-13 ingest contract — the service logs inbound frames.
        $msg = app(LabAnalyzerService::class)->log([
            'analyzer_name' => 'Sysmex XN-550', 'direction' => 'inbound',
            'message_type' => 'result', 'external_ref' => 'SX-001',
            'summary' => '2 results', 'payload' => 'OBR|1|...',
        ]);
        $this->assertEquals('received', $msg->status);
        $this->assertDatabaseHas('lab_analyzer_messages', ['external_ref' => 'SX-001']);
    }

    // ── B6.11 referrals ──────────────────────────────────────────

    public function test_referral_send_receive_cancel_lifecycle(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);

        $this->actingAs($user)->get('/laboratory/referrals')->assertForbidden();
        $this->grant($user, ['B6.11' => ['view', 'create', 'edit', 'void']]);

        TenantContext::set($user->company_id, $user->branch_id);
        $svc = app(LabReferralService::class);

        // Send out — item pipeline untouched.
        $referral = $svc->send($item, [
            'referred_to' => 'Muhimbili Reference',
            'expected_back_on' => now()->addDays(3)->toDateString(),
        ], $user);
        $this->assertEquals('sent', $referral->status);
        $this->assertEquals('received', $item->fresh()->status);

        // Duplicate live send-out refused.
        try {
            $svc->send($item->fresh(), ['referred_to' => 'Other Lab'], $user);
            $this->fail('duplicate send-out accepted');
        } catch (ValidationException) {
        }

        // Receive needs a summary.
        try {
            $svc->markReceived($referral->fresh(), '   ', $user);
            $this->fail('empty summary accepted');
        } catch (ValidationException) {
        }

        $referral = $svc->markReceived($referral->fresh(), 'CD4 420 cells/µL', $user);
        $this->assertEquals('received', $referral->status);
        $this->assertEquals('CD4 420 cells/µL', $referral->result_summary);

        // A second send-out can be cancelled with a reason.
        $r2 = $svc->send($item->fresh(), ['referred_to' => 'Muhimbili Reference'], $user);
        try {
            $svc->cancel($r2, ' ', $user);
            $this->fail('reasonless cancel accepted');
        } catch (ValidationException) {
        }
        $r2 = $svc->cancel($r2->fresh(), 'Sample haemolysed — recollecting', $user);
        $this->assertEquals('cancelled', $r2->status);
        $this->assertEquals('Sample haemolysed — recollecting', $r2->cancelled_reason);
    }

    // ── B6.12 stock ledger ───────────────────────────────────────

    public function test_stock_ledger_balances_fefo_and_guards(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/laboratory/stock')->assertForbidden();
        $this->actingAs($user)->post('/laboratory/stock/reagents', [])->assertForbidden();

        $this->grant($user, ['B6.12' => ['view', 'create', 'edit']]);
        $user = $user->fresh(); // drop the cached null primaryRole
        $this->actingAs($user)->get('/laboratory/stock')->assertOk();

        TenantContext::set($user->company_id, $user->branch_id);
        $reagent = LabReagent::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $svc = app(LabStockService::class);

        // Receipt adds stock (batch + expiry ride along).
        $svc->move($reagent, ['type' => 'receipt', 'quantity' => 10,
            'batch_no' => 'B1', 'expires_at' => now()->addMonth()->toDateString()], $user);
        $svc->move($reagent, ['type' => 'receipt', 'quantity' => 5,
            'batch_no' => 'B2', 'expires_at' => now()->addMonths(6)->toDateString()], $user);
        $this->assertEquals(15.0, $reagent->fresh()->balance());

        // Usage without a batch → FEFO picks the earliest-expiring (B1).
        $m = $svc->move($reagent, ['type' => 'usage', 'quantity' => 4, 'reason' => 'Run 12'], $user);
        $this->assertEquals(-4.0, (float) $m->quantity);
        $this->assertEquals('B1', $m->batch_no);
        $this->assertEquals(11.0, $reagent->fresh()->balance());

        // Usage without a reason → refused (I-5).
        try {
            $svc->move($reagent, ['type' => 'usage', 'quantity' => 1], $user);
            $this->fail('reasonless usage accepted');
        } catch (ValidationException) {
        }

        // Oversell → refused (I-3).
        try {
            $svc->move($reagent, ['type' => 'usage', 'quantity' => 99, 'reason' => 'x'], $user);
            $this->fail('overselling usage accepted');
        } catch (ValidationException) {
        }

        // Adjustment needs a direction + reason.
        $svc->move($reagent, ['type' => 'adjustment', 'quantity' => 2,
            'direction' => 'out', 'reason' => 'Broken vial'], $user);
        $this->assertEquals(9.0, $reagent->fresh()->balance());

        // Reagent CRUD via the routes.
        $this->actingAs($user)->post('/laboratory/stock/reagents', [
            'code' => 'AST-01', 'name' => 'AST reagent kit',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lab_reagents', ['code' => 'AST-01']);
    }

    // ── Cross-page permission matrix ─────────────────────────────

    public function test_new_pages_deny_without_their_page_key(): void
    {
        $user = $this->makeUser();

        foreach (['/laboratory/alerts', '/laboratory/qc', '/laboratory/analyzer-logs',
            '/laboratory/referrals', '/laboratory/stock'] as $page) {
            $this->actingAs($user)->get($page)->assertForbidden();
        }

        foreach (['B6.8', 'B6.9', 'B6.10', 'B6.11', 'B6.12'] as $key) {
            $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => $key]);
        }
    }

    public function test_closed_lanes_take_a_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.8' => ['view'], 'B6.9' => ['view'], 'B6.12' => ['view']]);

        $item = $this->receivedItem($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $value = LabResultValue::factory()->create([
            'value' => '1.5', 'flag' => 'critical_low',
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $ack = function ($at) use ($user, $item, $value) {
            LabCriticalAlert::create([
                'lab_result_value_id' => $value->id,
                'flag' => 'critical_low', 'parameter_name' => 'WBC',
                'result_value' => '1.5', 'unit_name' => 'x10^9/L',
                'raised_at' => now()->subDay(),
                'acknowledged_at' => $at, 'acknowledged_by' => $user->id,
                'lab_order_item_id' => $item->id,
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]);
        };
        $ack(now()->subDays(6));
        $ack(now());

        // Acknowledged lane — unbounded by default, bounded by
        // acknowledged_at when a window is picked.
        $this->actingAs($user)->get('/laboratory/alerts')
            ->assertInertia(fn ($page) => $page->has('acknowledged', 2));
        $this->actingAs($user)->get('/laboratory/alerts'
            .'?from='.now()->subDays(3)->toDateString().'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page->has('acknowledged', 1));

        // QC register bounds by performed_at.
        LabQcRecord::factory()->create([
            'performed_at' => now()->subDays(6),
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        LabQcRecord::factory()->create([
            'performed_at' => now(),
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->get('/laboratory/qc')
            ->assertInertia(fn ($page) => $page->has('records', 2));
        $this->actingAs($user)->get('/laboratory/qc'
            .'?from='.now()->subDays(3)->toDateString().'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('records', 1)
                ->where('filters.from', now()->subDays(3)->toDateString()));

        // Movement ledger bounds by created_at.
        $reagent = LabReagent::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $movement = function ($at) use ($reagent, $user) {
            $m = LabStockMovement::create([
                'lab_reagent_id' => $reagent->id, 'type' => 'receipt',
                'quantity' => 5, 'reason' => 'restock',
            ]);
            $m->forceFill(['created_at' => $at, 'created_by' => $user->id])->save();
        };
        $movement(now()->subDays(6));
        $movement(now());

        $this->actingAs($user)->get('/laboratory/stock')
            ->assertInertia(fn ($page) => $page->has('movements', 2));
        $this->actingAs($user)->get('/laboratory/stock'
            .'?from='.now()->subDays(3)->toDateString().'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page->has('movements', 1));
    }
}
