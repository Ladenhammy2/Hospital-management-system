<?php

namespace Tests\Feature\Laboratory;

use App\Models\AnalyzerTestMapping;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ExternalLab;
use App\Models\IntegrationKey;
use App\Models\Invoice;
use App\Models\LabAnalyzer;
use App\Models\LabAnalyzerMessage;
use App\Models\LabInterpretationTemplate;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabQcRecord;
use App\Models\LabReferral;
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
use Tests\TestCase;

/** A6 batch — test panels (A6.3), analyzer registry + mappings
 *  (A6.10/A6.11), interpretation templates (A6.15) and external
 *  referral labs (A6.18). Panels expand at order time and bill per
 *  the A9.21 rule; analyzer frames resolve to the registry by key
 *  then name, and per-analyzer mappings win the inbound resolution. */
class PanelsAnalyzersAndReferralsTest extends TestCase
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

    protected function test_(User $user, array $over = []): LabTest
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return LabTest::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    /** An order item `received` at the bench on a real accession. */
    protected function receivedItem(User $user, array $testOver = []): LabOrderItem
    {
        $visit = $this->consulting($user);
        $test = $this->test_($user, $testOver);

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

    // ---------------- A6.3 — panels ----------------

    public function test_panel_expands_into_component_items_and_bills_as_a_bundle(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.3' => ['view', 'create'], 'B5.7' => ['view', 'create']]);

        $a = $this->test_($user, ['name' => 'Cholesterol', 'price' => 5000]);
        $b = $this->test_($user, ['name' => 'Triglycerides', 'price' => 4000]);

        $this->actingAs($user)->post('/masters/lab-panels', [
            'name' => 'Lipid Profile', 'price' => 7000,
            'component_ids' => [$a->id, $b->id],
        ])->assertRedirect();

        $panel = LabTest::where('name', 'Lipid Profile')->sole();
        $this->assertTrue($panel->is_panel);
        $this->assertSame([$a->id, $b->id], $panel->components->pluck('id')->all());

        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $panel->id]],
        ])->assertRedirect();

        $order = LabOrder::latest('id')->first();
        $items = $order->items;
        $this->assertCount(2, $items);
        $this->assertSame([$a->id, $b->id], $items->pluck('lab_test_id')->sort()->values()->all());
        $this->assertTrue($items->every(fn ($i) => $i->panel_test_id === $panel->id));

        // A9.21 — priced panel: one bundle line + zero detail rows.
        $bill = Invoice::where('source_type', 'lab_order')->where('source_id', $order->id)->sole();
        $bundle = $bill->items()->where('source_type', 'lab_panel')->sole();
        $this->assertSame(7000.0, (float) $bundle->total);
        $this->assertSame('Lipid Profile', $bundle->description);
        $this->assertSame(7000.0, (float) $bill->total);
        $this->assertTrue(
            $bill->items()->where('source_type', 'lab_order_item')->get()
                ->every(fn ($i) => (float) $i->total === 0.0)
        );
    }

    public function test_unpriced_panel_bills_components_at_their_own_prices(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.3' => ['view', 'create'], 'B5.7' => ['view', 'create']]);

        $a = $this->test_($user, ['name' => 'TSH', 'price' => 6000]);
        $b = $this->test_($user, ['name' => 'FT4', 'price' => 6000]);

        $this->actingAs($user)->post('/masters/lab-panels', [
            'name' => 'Thyroid Profile',
            'component_ids' => [$a->id, $b->id],
        ])->assertRedirect();
        $panel = LabTest::where('name', 'Thyroid Profile')->sole();

        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $panel->id]],
        ])->assertRedirect();

        $order = LabOrder::latest('id')->first();
        $bill = Invoice::where('source_type', 'lab_order')->where('source_id', $order->id)->sole();
        $this->assertFalse($bill->items()->where('source_type', 'lab_panel')->exists());
        $this->assertSame(12000.0, (float) $bill->total);
    }

    public function test_panel_component_dedupes_against_a_direct_pick(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.3' => ['view', 'create'], 'B5.7' => ['view', 'create']]);

        $a = $this->test_($user, ['name' => 'Cholesterol', 'price' => 5000]);
        $b = $this->test_($user, ['name' => 'Triglycerides', 'price' => 4000]);

        $this->actingAs($user)->post('/masters/lab-panels', [
            'name' => 'Lipid Profile', 'component_ids' => [$a->id, $b->id],
        ])->assertRedirect();
        $panel = LabTest::where('name', 'Lipid Profile')->sole();

        $visit = $this->consulting($user);
        // The same component picked directly AND inside the panel —
        // the unique (order, test) key must not be hit twice.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $a->id], ['lab_test_id' => $panel->id]],
        ])->assertRedirect();

        $order = LabOrder::latest('id')->first();
        $this->assertCount(2, $order->items);
        $this->assertSame(1, $order->items->where('lab_test_id', $a->id)->count());
    }

    public function test_empty_panel_and_nested_panel_are_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.3' => ['view', 'create'], 'B5.7' => ['view', 'create']]);

        $a = $this->test_($user, ['name' => 'Component A']);
        $b = $this->test_($user, ['name' => 'Component B']);

        // Panels can't nest — the exists rule demands is_panel=false.
        $nested = $this->test_($user, ['name' => 'Outer Panel', 'is_panel' => true]);
        $this->actingAs($user)->post('/masters/lab-panels', [
            'name' => 'Bad Panel', 'component_ids' => [$a->id, $nested->id],
        ])->assertSessionHasErrors('component_ids.1');

        // A valid but empty panel is refused AT ORDER time.
        $this->actingAs($user)->post('/masters/lab-panels', [
            'name' => 'Real Panel', 'component_ids' => [$a->id, $b->id],
        ])->assertRedirect();
        $panel = LabTest::where('name', 'Real Panel')->sole();
        $panel->components()->detach();

        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $panel->id]],
        ])->assertSessionHasErrors('tests');
    }

    public function test_panel_used_by_orders_refuses_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.3' => ['view', 'create', 'void'], 'B5.7' => ['view', 'create']]);

        $a = $this->test_($user, ['name' => 'Comp A']);
        $b = $this->test_($user, ['name' => 'Comp B']);
        $this->actingAs($user)->post('/masters/lab-panels', [
            'name' => 'Panel X', 'component_ids' => [$a->id, $b->id],
        ])->assertRedirect();
        $panel = LabTest::where('name', 'Panel X')->sole();

        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $panel->id]],
        ])->assertRedirect();

        $this->actingAs($user)->delete("/masters/lab-panels/{$panel->id}")
            ->assertSessionHasErrors('delete');
        $this->assertFalse($panel->fresh()->trashed());
    }

    // ---------------- A6.10 + A6.11 — analyzer registry & mappings ----------------

    public function test_analyzer_registry_crud_and_frame_resolution(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.10' => ['view', 'create', 'edit', 'void']]);
        TenantContext::set($user->company_id, $user->branch_id);

        [$key] = IntegrationKey::mint('cobas-6000', 'lab_analyzer');

        $this->actingAs($user)->post('/masters/lab-analyzers', [
            'branch_id' => $user->branch_id, 'code' => 'CHEM-1',
            'name' => 'Cobas c111', 'model' => 'Roche c111',
            'integration_key_id' => $key->id,
        ])->assertRedirect();

        $analyzer = LabAnalyzer::sole();
        $this->assertSame($user->branch_id, $analyzer->branch_id);
        $this->assertSame($key->id, $analyzer->integration_key_id);

        // A frame authenticated by the linked key resolves the row.
        $log = app(LabAnalyzerService::class);
        $msg = $log->log([
            'analyzer_name' => 'anything', 'direction' => 'inbound',
            'summary' => 'frame', 'integration_key_id' => $key->id,
        ]);
        $this->assertSame($analyzer->id, $msg->analyzer_id);

        // Fallback: name match for unkeyed frames.
        $msg2 = $log->log([
            'analyzer_name' => 'Cobas c111', 'direction' => 'inbound', 'summary' => 'frame2',
        ]);
        $this->assertSame($analyzer->id, $msg2->analyzer_id);

        // Unknown instrument → null, name still kept.
        $msg3 = $log->log([
            'analyzer_name' => 'Mystery 9000', 'direction' => 'inbound', 'summary' => 'frame3',
        ]);
        $this->assertNull($msg3->analyzer_id);
    }

    public function test_analyzer_mapping_wins_the_inbound_code_resolution(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.10' => ['view', 'create'], 'A6.11' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $item = $this->receivedItem($user);
        $param = LabTestParameter::factory()->create([
            'company_id' => $user->company_id, 'code' => 'HGB', 'name' => 'Haemoglobin',
            'value_type' => 'numeric',
        ]);
        $item->test->parameters()->attach($param->id, ['display_order' => 1]);
        $acc = $item->latestSample()->accession_number;

        [$key] = IntegrationKey::mint('mindray-bc', 'lab_analyzer');
        $this->actingAs($user)->post('/masters/lab-analyzers', [
            'branch_id' => $user->branch_id, 'code' => 'HEMA-1',
            'name' => 'Mindray BC-5150', 'integration_key_id' => $key->id,
        ])->assertRedirect();
        $analyzer = LabAnalyzer::sole();

        // The machine calls HGB "HB" — the mapping row teaches it.
        $this->actingAs($user)->post("/masters/lab-analyzers/{$analyzer->id}/mappings", [
            'lab_test_parameter_id' => $param->id, 'analyte_code' => 'HB',
        ])->assertRedirect();
        $this->assertDatabaseHas('analyzer_test_mappings', [
            'lab_analyzer_id' => $analyzer->id,
            'lab_test_parameter_id' => $param->id,
            'analyte_code' => 'HB',
        ]);

        $log = app(LabAnalyzerService::class);
        $msg = $log->log([
            'analyzer_name' => 'Mindray BC-5150', 'direction' => 'inbound',
            'message_type' => 'ORU^R01', 'summary' => 'Result frame',
            'payload' => "accession,code,value,unit\n{$acc},HB,13.9,g/dL",
            'integration_key_id' => $key->id,
        ]);
        $this->assertSame($analyzer->id, $msg->analyzer_id);

        $mapped = app(LabAnalyzerMappingService::class)->mapInbound($msg, $key);
        $this->assertSame('mapped', $mapped->status);
        $result = LabResult::sole();
        $this->assertSame($param->id, $result->values->sole()->lab_test_parameter_id);
        $this->assertSame(13.9, (float) $result->values->sole()->value_numeric);
    }

    public function test_qc_record_links_the_registered_analyzer(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.9' => ['view', 'create'], 'A6.10' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $analyzer = new LabAnalyzer;
        $analyzer->forceFill([
            'branch_id' => $user->branch_id, 'code' => 'CHEM-9',
            'name' => 'Cobas e411', 'active' => true,
        ])->save();

        $this->actingAs($user)->post('/laboratory/qc', [
            'control_level' => 'Level 1', 'observed_value' => '98',
            'expected_low' => '95', 'expected_high' => '105',
            'analyzer_id' => $analyzer->id,
        ])->assertRedirect();

        $record = LabQcRecord::sole();
        $this->assertSame($analyzer->id, $record->analyzer_id);
        // The free-text name mirrors the registry row automatically.
        $this->assertSame('Cobas e411', $record->instrument_name);
        $this->assertTrue($record->passed);
    }

    // ---------------- A6.15 — interpretation templates ----------------

    public function test_interpretation_template_crud_via_master_routes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.15' => ['view', 'create', 'edit']]);

        $this->actingAs($user)->post('/masters/lab-interpretation-templates', [
            'code' => 'LIT-NORM', 'name' => 'Within normal limits',
            'body' => 'All parameters are within their reference ranges. No abnormality detected.',
        ])->assertRedirect();

        $tpl = LabInterpretationTemplate::sole();
        $this->assertSame('Within normal limits', $tpl->name);
        $this->assertNull($tpl->lab_section_id);

        $this->actingAs($user)->get('/masters/lab-interpretation-templates')
            ->assertOk();
    }

    // ---------------- A6.18 — external labs ----------------

    public function test_external_lab_master_and_referral_link(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A6.18' => ['view', 'create'], 'B6.11' => ['view', 'create']]);

        $this->actingAs($user)->post('/masters/external-labs', [
            'code' => 'LANCET', 'name' => 'Lancet Laboratories',
            'phone' => '+255700000000',
        ])->assertRedirect();
        $lab = ExternalLab::sole();

        $item = $this->receivedItem($user);
        $this->actingAs($user)->post('/laboratory/referrals', [
            'lab_order_item_id' => $item->id,
            'external_lab_id' => $lab->id,
        ])->assertRedirect();

        $referral = LabReferral::sole();
        $this->assertSame($lab->id, $referral->external_lab_id);
        // The name snapshots at send time.
        $this->assertSame('Lancet Laboratories', $referral->referred_to);
        $this->assertSame('sent', $referral->status);
    }

    public function test_referral_free_text_still_works_without_a_lab_pick(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.11' => ['view', 'create']]);

        $item = $this->receivedItem($user);
        $this->actingAs($user)->post('/laboratory/referrals', [
            'lab_order_item_id' => $item->id,
            'referred_to' => 'Some Ad-hoc Lab',
        ])->assertRedirect();

        $referral = LabReferral::sole();
        $this->assertNull($referral->external_lab_id);
        $this->assertSame('Some Ad-hoc Lab', $referral->referred_to);
    }
}
