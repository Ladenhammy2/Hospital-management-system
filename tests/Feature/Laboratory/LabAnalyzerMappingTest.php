<?php

namespace Tests\Feature\Laboratory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\IntegrationKey;
use App\Models\LabAnalyzerMessage;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\LabAnalyzerMappingService;
use App\Services\LabAnalyzerService;
use App\Services\LabSampleService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B6.10 — frame→result mapping: HL7 + CSV dialects parse to
 *  accession → lab_sample → order items; matching observations enter
 *  through the real result engine (C-4 flags, SoD-preserved — a
 *  machine draft is preliminary until a human validates), under a
 *  provisioned locked service-account; failures mark the frame
 *  `error` with the reason; reprocess + outbound dispatch are
 *  operator actions under B6.10 edit. */
class LabAnalyzerMappingTest extends TestCase
{
    use RefreshDatabase;

    protected LabAnalyzerService $log;
    protected LabAnalyzerMappingService $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = app(LabAnalyzerService::class);
        $this->mapper = app(LabAnalyzerMappingService::class);
    }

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

    /** The lab credential — pins analyzer + company/branch (V-13). */
    protected function key(User $user, string $name = 'cobas-6000'): array
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return IntegrationKey::mint($name, 'lab_analyzer');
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

    /** An order item `received` at the bench on a real accession. */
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

    protected function mapParam(LabTest $test, array $over = []): LabTestParameter
    {
        $p = LabTestParameter::factory()->create($over);
        $test->parameters()->attach($p->id, ['display_order' => $over['display_order'] ?? 1]);

        return $p;
    }

    /** A logged inbound frame ready to map. */
    protected function inbound(IntegrationKey $key, string $payload, array $over = []): LabAnalyzerMessage
    {
        return $this->log->log(array_merge([
            'analyzer_name' => $key->name,
            'direction' => 'inbound',
            'message_type' => 'ORU^R01',
            'summary' => 'Result frame',
            'payload' => $payload,
            'integration_key_id' => $key->id,
        ], $over));
    }

    protected function hl7(string $acc, array $obs): string
    {
        $obx = '';
        foreach ($obs as $i => $o) {
            $n = $i + 1;
            $obx .= "OBX|{$n}|NM|{$o[0]}^{$o[0]} name^LN||{$o[1]}|{$o[2]}|||N|||F\r\n";
        }

        return "MSH|^~\\&|ANALYZER|||LAB|20261220120000||ORU^R01|1|P|2.5\r\n"
            ."PID|1||PAT-1||Doe^John\r\n"
            ."OBR|1||{$acc}|CBC^Panel\r\n".$obx;
    }

    // ---------------- happy paths ----------------

    public function test_hl7_frame_maps_to_a_preliminary_result(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $param = $this->mapParam($item->test, [
            'company_id' => $user->company_id, 'code' => 'HGB', 'name' => 'Haemoglobin',
            'value_type' => 'numeric',
        ]);
        $acc = $item->latestSample()->accession_number;
        [$key] = $this->key($user);

        $msg = $this->inbound($key, $this->hl7($acc, [['HGB', '13.5', 'g/dL']]));
        $mapped = $this->mapper->mapInbound($msg, $key);

        $this->assertSame('mapped', $mapped->status);
        $this->assertNotNull($mapped->processed_at);

        $result = LabResult::where('lab_order_item_id', $item->id)->sole();
        $this->assertSame('preliminary', $result->status);
        $this->assertSame($mapped->lab_result_id, $result->id);
        $this->assertSame(13.5, (float) $result->values->sole()->value_numeric);
        $this->assertSame('resulted', $item->fresh()->status);

        // The machine actor — a locked service-account, not a human.
        $enterer = $result->enteredBy;
        $this->assertSame('locked', $enterer->status);
        $this->assertStringContainsString($key->name, $enterer->name);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.10', 'record_id' => $msg->id,
        ]);
    }

    public function test_csv_dialect_maps_too(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $this->mapParam($item->test, [
            'company_id' => $user->company_id, 'code' => 'GLU', 'name' => 'Glucose',
            'value_type' => 'numeric',
        ]);
        $acc = $item->latestSample()->accession_number;
        [$key] = $this->key($user);

        $msg = $this->inbound($key, "accession,code,value,unit\n{$acc},GLU,95,mg/dL");
        $mapped = $this->mapper->mapInbound($msg, $key);

        $this->assertSame('mapped', $mapped->status);
        $this->assertSame(95.0, (float) LabResult::sole()->values->sole()->value_numeric);
    }

    public function test_analyzer_code_alias_resolves_the_parameter(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        // The instrument says "HB"; our dictionary code is "HGB".
        $param = LabTestParameter::factory()->create([
            'company_id' => $user->company_id, 'code' => 'HGB',
            'name' => 'Haemoglobin', 'value_type' => 'numeric',
        ]);
        $param->forceFill(['analyzer_code' => 'HB'])->save();
        $item->test->parameters()->attach($param->id, ['display_order' => 1]);

        $acc = $item->latestSample()->accession_number;
        [$key] = $this->key($user);

        $msg = $this->inbound($key, $this->hl7($acc, [['HB', '11.2', 'g/dL']]));
        $this->mapper->mapInbound($msg, $key);

        $this->assertSame('mapped', $msg->fresh()->status);
        $this->assertSame($param->id, LabResult::sole()->values->sole()->lab_test_parameter_id);
    }

    // ---------------- failure paths ----------------

    public function test_unknown_accession_marks_error(): void
    {
        $user = $this->makeUser();
        [$key] = $this->key($user);

        $msg = $this->inbound($key, $this->hl7('LAB-999999', [['HGB', '13.0', 'g/dL']]));
        $mapped = $this->mapper->mapInbound($msg, $key);

        $this->assertSame('error', $mapped->status);
        $this->assertStringContainsString('unknown sample', $mapped->error_detail);
        $this->assertSame(0, LabResult::count());
    }

    public function test_rejected_sample_marks_error(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $acc = $item->latestSample()->accession_number;
        $item->latestSample()->forceFill(['status' => 'rejected'])->save();
        [$key] = $this->key($user);

        $msg = $this->inbound($key, $this->hl7($acc, [['HGB', '13.0', 'g/dL']]));
        $this->mapper->mapInbound($msg, $key);

        $this->assertSame('error', $msg->fresh()->status);
        $this->assertStringContainsString('rejected', $msg->fresh()->error_detail);
    }

    public function test_no_matching_analyte_marks_error(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $this->mapParam($item->test, [
            'company_id' => $user->company_id, 'code' => 'HGB', 'name' => 'Hb',
        ]);
        $acc = $item->latestSample()->accession_number;
        [$key] = $this->key($user);

        $msg = $this->inbound($key, $this->hl7($acc, [['ZZZ', '1.0', 'x']]));
        $this->mapper->mapInbound($msg, $key);

        $this->assertSame('error', $msg->fresh()->status);
        $this->assertSame(0, LabResult::count());
    }

    public function test_garbage_payload_marks_error(): void
    {
        $user = $this->makeUser();
        [$key] = $this->key($user);

        $msg = $this->inbound($key, "<<<not a frame>>>");
        $this->mapper->mapInbound($msg, $key);

        $this->assertSame('error', $msg->fresh()->status);
        $this->assertNotEmpty($msg->fresh()->error_detail);
    }

    public function test_verified_item_is_not_rewritten(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $this->mapParam($item->test, [
            'company_id' => $user->company_id, 'code' => 'HGB', 'name' => 'Hb',
        ]);
        $item->forceFill(['status' => 'verified'])->save();
        $acc = $item->latestSample()->accession_number;
        [$key] = $this->key($user);

        $msg = $this->inbound($key, $this->hl7($acc, [['HGB', '13.0', 'g/dL']]));
        $this->mapper->mapInbound($msg, $key);

        $this->assertSame('error', $msg->fresh()->status);
        $this->assertStringContainsString('awaiting a result', $msg->fresh()->error_detail);
    }

    // ---------------- machine actor + SoD ----------------

    public function test_machine_result_still_needs_a_human_second_signature(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $this->mapParam($item->test, [
            'company_id' => $user->company_id, 'code' => 'HGB', 'name' => 'Hb',
            'value_type' => 'numeric',
        ]);
        $acc = $item->latestSample()->accession_number;
        [$key] = $this->key($user);

        $msg = $this->inbound($key, $this->hl7($acc, [['HGB', '13.0', 'g/dL']]));
        $this->mapper->mapInbound($msg, $key);
        $result = LabResult::sole();

        // The machine account cannot validate its own entry (SoD) —
        // and it holds no B6.6S override.
        $machine = $result->enteredBy;
        try {
            app(\App\Services\LabResultService::class)->verify($result, $machine);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('result', $e->errors());
        }
        $this->assertSame('preliminary', $result->fresh()->status);
    }

    // ---------------- reprocess + dispatch ----------------

    public function test_reprocess_reruns_the_pipeline(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.10' => ['view', 'edit']]);
        $item = $this->receivedItem($user);
        $this->mapParam($item->test, [
            'company_id' => $user->company_id, 'code' => 'HGB', 'name' => 'Hb',
            'value_type' => 'numeric',
        ]);
        $acc = $item->latestSample()->accession_number;
        [$key] = $this->key($user);

        // Frame arrives before the analyte alias exists → error…
        $paramless = LabTestParameter::factory()->create([
            'company_id' => $user->company_id, 'code' => 'WBC', 'name' => 'WBC',
        ]);
        $item->test->parameters()->attach($paramless->id, ['display_order' => 2]);
        $msg = $this->inbound($key, $this->hl7($acc, [['WBCX', '7.5', 'x10^9']]));
        $this->mapper->mapInbound($msg, $key);
        $this->assertSame('error', $msg->fresh()->status);

        // …register the alias, reprocess over HTTP → mapped.
        $paramless->forceFill(['analyzer_code' => 'WBCX'])->save();
        $this->actingAs($user)
            ->post("/laboratory/analyzer-messages/{$msg->id}/reprocess")
            ->assertSessionHas('success');
        $this->assertSame('mapped', $msg->fresh()->status);
        $this->assertSame(1, LabResult::count());
    }

    public function test_reprocess_guards_status_and_capability(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.10' => ['view', 'edit']]);
        $viewer = $this->colleague($user);
        $this->grant($viewer, ['B6.10' => ['view']]);
        [$key] = $this->key($user);

        // A mapped frame is not reprocessable.
        TenantContext::set($user->company_id, $user->branch_id);
        $sent = $this->log->log([
            'analyzer_name' => $key->name, 'direction' => 'inbound',
            'summary' => 'done', 'status' => 'mapped',
            'integration_key_id' => $key->id,
        ]);
        try {
            $this->mapper->reprocess($sent, $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('message', $e->errors());
        }

        // HTTP: view-only cap → 403 on both write routes.
        $this->actingAs($viewer)
            ->post("/laboratory/analyzer-messages/{$sent->id}/reprocess")->assertForbidden();
    }

    public function test_dispatch_builds_an_outbound_order_frame(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.10' => ['view', 'edit']]);
        $item = $this->receivedItem($user);
        $order = $item->order;
        $acc = $item->latestSample()->accession_number;

        $this->actingAs($user)
            ->post("/laboratory/orders/{$order->id}/analyzer-dispatch", [
                'analyzer_name' => 'cobas-6000',
            ])->assertSessionHas('success');

        $msg = LabAnalyzerMessage::sole();
        $this->assertSame('outbound', $msg->direction);
        $this->assertSame('sent', $msg->status);
        $this->assertSame('ORM^O01', $msg->message_type);
        $this->assertStringContainsString('OBR|1||'.$acc, $msg->payload);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B6.10', 'record_id' => $msg->id,
        ]);
    }

    public function test_dispatch_validates_target_and_open_lines(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.10' => ['view', 'edit']]);
        $item = $this->receivedItem($user);
        $order = $item->order;

        $this->actingAs($user)
            ->post("/laboratory/orders/{$order->id}/analyzer-dispatch", ['analyzer_name' => ''])
            ->assertSessionHasErrors('analyzer_name');

        $item->forceFill(['status' => 'cancelled'])->save();
        $this->actingAs($user)
            ->post("/laboratory/orders/{$order->id}/analyzer-dispatch", ['analyzer_name' => 'cobas-6000'])
            ->assertSessionHasErrors('order');
    }

    // ---------------- full wire ----------------

    public function test_ingest_endpoint_maps_the_frame_in_band(): void
    {
        $user = $this->makeUser();
        $item = $this->receivedItem($user);
        $this->mapParam($item->test, [
            'company_id' => $user->company_id, 'code' => 'HGB', 'name' => 'Hb',
            'value_type' => 'numeric',
        ]);
        $acc = $item->latestSample()->accession_number;
        [, $token] = $this->key($user);

        $response = $this->postJson('/api/lab/analyzer-messages', [
            'direction' => 'inbound',
            'message_type' => 'ORU^R01',
            'external_ref' => $acc,
            'summary' => 'Result frame — 1 analyte',
            'payload' => $this->hl7($acc, [['HGB', '14.1', 'g/dL']]),
        ], ['Authorization' => "Bearer {$token}"]);

        $response->assertCreated()
            ->assertJsonPath('status', 'mapped')
            ->assertJsonStructure(['id', 'status', 'result_id']);

        $row = LabAnalyzerMessage::withoutGlobalScopes()->find($response->json('id'));
        $this->assertSame('mapped', $row->status);
        $this->assertNotNull($row->integration_key_id);
        $this->assertSame(14.1, (float) LabResult::sole()->values->sole()->value_numeric);
    }
}
