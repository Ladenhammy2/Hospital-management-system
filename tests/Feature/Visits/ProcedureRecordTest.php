<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\ProcedureRecord;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Room;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.8/B4.9 — the structured operative record: a versioned document
 *  (op note always; anaesthesia chart under deep anaesthesia) dictating
 *  draft → final → approved behind Z-4 two-signature SoD (B4.8S
 *  override), the C-5 amendment chain, the documents-complete gate that
 *  rolls the item to `approved`, the chart read-back that exposes the
 *  body only post-approval, and the signed-only print. Every route
 *  behind its key; every binding re-verified post-tenant (S-7). */
class ProcedureRecordTest extends TestCase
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
        $user->unsetRelation('primaryRole');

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

    protected function proc(User $user, array $over = []): Procedure
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Procedure::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    protected function orderOn(Visit $visit, User $user, array $procs, array $over = []): ProcedureOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", array_merge([
            'priority' => 'routine',
            'procedures' => collect($procs)->map(fn ($p) => is_array($p) ? $p : ['procedure_id' => $p])->all(),
        ], $over))->assertRedirect();

        return ProcedureOrder::latest('id')->first();
    }

    /** Run an order line to `done` the desk way. */
    protected function doneItem(User $user, array $procOver = [], array $orderOver = []): ProcedureOrderItem
    {
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, array_merge(['price' => 5000], $procOver))->id], $orderOver);
        $bill = Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)->first();
        $bill->forceFill(['payer' => 'sponsor'])->save();

        $item = $order->items()->sole();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'perform_note' => 'routine close',
        ])->assertRedirect();

        return $item->fresh();
    }

    /** Dictate + submit a record through the endpoints. */
    protected function submitRecord(User $user, ProcedureOrderItem $item, string $doc = 'op_note'): ProcedureRecord
    {
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/record", [
            'doc_type' => $doc,
            'technique' => 'standard aseptic technique',
            'findings' => 'findings as expected',
            'outcome' => 'tolerated well — discharged',
        ])->assertRedirect();

        $record = $item->fresh()->currentRecord($doc);
        $this->actingAs($user)->post("/procedure-room/records/{$record->id}/finalize")->assertRedirect();

        return $record->fresh();
    }

    public function test_dictate_finalize_approve_and_print(): void
    {
        $dictator = $this->makeUser();
        $this->grant($dictator, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.8' => ['view', 'create', 'edit']]);
        $approver = $this->makeUser();
        $this->grant($approver, ['B4.8' => ['view', 'approve'], 'B4.9' => ['view']]);
        TenantContext::set($dictator->company_id, $dictator->branch_id);
        $approver->forceFill(['company_id' => $dictator->company_id, 'branch_id' => $dictator->branch_id])->save();

        $item = $this->doneItem($dictator);
        $record = $this->submitRecord($dictator, $item);

        $this->assertSame('final', $record->status);
        $this->assertSame('documented', $item->fresh()->status);

        $this->actingAs($approver)->post("/procedure-room/records/{$record->id}/approve")->assertRedirect();

        $record->refresh();
        $this->assertSame($approver->id, $record->approved_by);
        $this->assertSame('approved', $item->fresh()->status);

        // B4.9 — the signed document prints.
        $this->actingAs($approver)->get("/procedure-room/records/{$record->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Procedures/PrintRecord')
                ->where('record.doc_type', 'op_note')
                ->where('record.version', 1));

        $this->assertDatabaseHas('audit_entries',
            ['module' => 'procedures', 'page_key' => 'B4.8', 'action' => 'update']);
    }

    public function test_every_verb_denied_without_its_cap(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $item = $this->doneItem($user);

        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/record")->assertForbidden();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/record",
            ['doc_type' => 'op_note', 'outcome' => 'x'])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.8']);
    }

    public function test_self_approval_is_refused_under_z4(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'],
            'B4.8' => ['view', 'create', 'edit', 'approve']]);
        $item = $this->doneItem($user);
        $record = $this->submitRecord($user, $item);

        // Same person dictated it — Z-4 refuses the second signature.
        $this->actingAs($user)->post("/procedure-room/records/{$record->id}/approve")
            ->assertSessionHasErrors('record');
        $this->assertNull($record->fresh()->approved_at);
        $this->assertSame('documented', $item->fresh()->status);
    }

    public function test_b48s_overrides_self_approval(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'],
            'B4.8' => ['view', 'create', 'edit', 'approve'], 'B4.8S' => ['approve']]);
        $item = $this->doneItem($user);
        $record = $this->submitRecord($user, $item);

        $this->actingAs($user)->post("/procedure-room/records/{$record->id}/approve")->assertRedirect();
        $this->assertSame($user->id, $record->fresh()->approved_by);
        $this->assertSame('approved', $item->fresh()->status);
    }

    public function test_reject_bounces_to_draft_and_item_to_done(): void
    {
        $dictator = $this->makeUser();
        $this->grant($dictator, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.8' => ['view', 'create', 'edit']]);
        $approver = $this->makeUser();
        $approver->forceFill(['company_id' => $dictator->company_id, 'branch_id' => $dictator->branch_id])->save();
        $this->grant($approver, ['B4.8' => ['view', 'approve']]);

        $item = $this->doneItem($dictator);
        $record = $this->submitRecord($dictator, $item);
        $this->assertSame('documented', $item->fresh()->status);

        $this->actingAs($approver)->post("/procedure-room/records/{$record->id}/reject", [
            'reason' => 'missing the EBL line',
        ])->assertRedirect();

        $record->refresh();
        $this->assertSame('draft', $record->status);
        $this->assertSame('missing the EBL line', $record->rejected_reason);
        $this->assertSame('done', $item->fresh()->status);
    }

    public function test_amend_preserves_the_approved_version_in_a_chain(): void
    {
        $dictator = $this->makeUser();
        $this->grant($dictator, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.8' => ['view', 'create', 'edit']]);
        $approver = $this->makeUser();
        $approver->forceFill(['company_id' => $dictator->company_id, 'branch_id' => $dictator->branch_id])->save();
        $this->grant($approver, ['B4.8' => ['view', 'approve']]);

        $item = $this->doneItem($dictator);
        $record = $this->submitRecord($dictator, $item);
        $this->actingAs($approver)->post("/procedure-room/records/{$record->id}/approve")->assertRedirect();
        $this->assertSame('approved', $item->fresh()->status);

        // C-5 — the correction opens v2; v1 stays, marked amended.
        $this->actingAs($dictator)->post("/procedure-room/records/{$record->id}/amend", [
            'reason' => 'wrong EBL quoted',
        ])->assertRedirect();

        $v1 = $record->fresh();
        $this->assertSame('amended', $v1->status);
        $this->assertNotNull($v1->approved_at);   // stamps preserved

        $v2 = $item->fresh()->currentRecord('op_note');
        $this->assertSame(2, $v2->version);
        $this->assertSame('draft', $v2->status);
        $this->assertSame($v1->id, $v2->amends_id);
        $this->assertSame('wrong EBL quoted', $v2->amendment_reason);
        $this->assertSame('documented', $item->fresh()->status);
    }

    public function test_record_refused_before_the_item_is_done(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.8' => ['view', 'create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $order->items()->sole();

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/record", [
            'doc_type' => 'op_note', 'outcome' => 'x',
        ])->assertSessionHasErrors('record');
        $this->assertSame(0, $item->records()->count());
    }

    public function test_documented_item_sits_in_the_awaiting_signoff_lane(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['view', 'edit'], 'B4.8' => ['view', 'create', 'edit']]);
        $item = $this->doneItem($user);
        $this->submitRecord($user, $item);

        $this->withoutVite();
        $this->actingAs($user)->get('/procedure-room')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('lanes.awaiting_signoff', 1)
                ->where('lanes.awaiting_signoff.0.id', $item->id)
                ->where('stats.awaiting_signoff', 1));
    }

    public function test_chart_exposes_the_body_only_after_approval(): void
    {
        $dictator = $this->makeUser();
        $this->grant($dictator, ['B5.2' => ['view'], 'B5.9' => ['create'], 'B4.6' => ['edit'],
            'B4.8' => ['view', 'create', 'edit']]);
        $approver = $this->makeUser();
        $approver->forceFill(['company_id' => $dictator->company_id, 'branch_id' => $dictator->branch_id])->save();
        $this->grant($approver, ['B4.8' => ['approve']]);

        $visit = $this->consulting($dictator);
        $order = $this->orderOn($visit, $dictator, [$this->proc($dictator, ['price' => 5000])->id]);
        Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)
            ->first()->forceFill(['payer' => 'sponsor'])->save();
        $item = $order->items()->sole();
        $this->actingAs($dictator)->post("/procedure-room/items/{$item->id}/start");
        $this->actingAs($dictator)->post("/procedure-room/items/{$item->id}/complete", ['perform_note' => 'x']);

        $chart = fn () => $this->actingAs($dictator)
            ->get("/visits/{$visit->id}/consult")
            ->assertOk();

        // Submitted but unsigned — pipeline shows, body doesn't.
        $record = $this->submitRecord($dictator, $item->fresh());
        $chart()->assertInertia(fn ($page) => $page
            ->where('encounter.procedure_orders.0.items.0.records', []));

        $this->actingAs($approver)->post("/procedure-room/records/{$record->id}/approve")->assertRedirect();

        // C-6 analogue — the approved document's body reads back.
        $chart()->assertInertia(fn ($page) => $page
            ->has('encounter.procedure_orders.0.items.0.records', 1)
            ->where('encounter.procedure_orders.0.items.0.records.0.findings', 'findings as expected')
            ->where('encounter.procedure_orders.0.items.0.records.0.outcome', 'tolerated well — discharged'));
    }

    public function test_deep_anaesthesia_gates_approval_on_both_documents(): void
    {
        $dictator = $this->makeUser();
        $this->grant($dictator, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.8' => ['view', 'create', 'edit']]);
        $approver = $this->makeUser();
        $approver->forceFill(['company_id' => $dictator->company_id, 'branch_id' => $dictator->branch_id])->save();
        $this->grant($approver, ['B4.8' => ['view', 'approve']]);

        // Sedation line — the anaesthesia chart is a required document.
        $visit = $this->consulting($dictator);
        $order = $this->orderOn($visit, $dictator, [[
            'procedure_id' => $this->proc($dictator, ['price' => 20000])->id,
            'anesthesia' => 'sedation',
        ]]);
        Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)
            ->first()->forceFill(['payer' => 'sponsor'])->save();
        $item = $order->items()->sole();
        $this->actingAs($dictator)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();
        $this->actingAs($dictator)->post("/procedure-room/items/{$item->id}/complete", ['perform_note' => 'x'])->assertRedirect();

        $opNote = $this->submitRecord($dictator, $item->fresh(), 'op_note');
        $this->actingAs($approver)->post("/procedure-room/records/{$opNote->id}/approve")->assertRedirect();

        // Op note signed — item stays `documented`: the chart is pending.
        $this->assertSame('documented', $item->fresh()->status);

        $chart = $this->submitRecord($dictator, $item->fresh(), 'anaesthesia');
        $this->actingAs($approver)->post("/procedure-room/records/{$chart->id}/approve")->assertRedirect();

        // Both signed — the documents-complete gate rolls the item.
        $this->assertSame('approved', $item->fresh()->status);
    }

    public function test_anaesthesia_doc_refused_when_no_anaesthesia_on_the_line(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.8' => ['view', 'create', 'edit']]);
        $item = $this->doneItem($user);   // no anesthesia → op_note only

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/record", [
            'doc_type' => 'anaesthesia', 'outcome' => 'x',
        ])->assertSessionHasErrors('doc_type');
    }

    public function test_print_refuses_unsigned_versions_and_missing_cap(): void
    {
        $dictator = $this->makeUser();
        $this->grant($dictator, ['B5.9' => ['create'], 'B4.6' => ['edit'],
            'B4.8' => ['view', 'create', 'edit', 'approve'], 'B4.8S' => ['approve'], 'B4.9' => ['view']]);
        $item = $this->doneItem($dictator);
        $record = $this->submitRecord($dictator, $item);

        // Unsigned → 404 (no unsigned version ever prints).
        $this->actingAs($dictator)->get("/procedure-room/records/{$record->id}/print")->assertNotFound();

        $this->actingAs($dictator)->post("/procedure-room/records/{$record->id}/approve");
        $this->actingAs($dictator)->get("/procedure-room/records/{$record->id}/print")->assertOk();

        // No B4.9 → forbidden.
        $other = $this->makeUser();
        $other->forceFill(['company_id' => $dictator->company_id, 'branch_id' => $dictator->branch_id])->save();
        $this->grant($other, ['B4.8' => ['view']]);
        $this->actingAs($other)->get("/procedure-room/records/{$record->id}/print")->assertForbidden();
    }

    public function test_foreign_tenant_item_and_record_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'],
            'B4.8' => ['view', 'create', 'edit', 'approve'], 'B4.8S' => ['approve'], 'B4.9' => ['view']]);
        $item = $this->doneItem($user);
        $record = $this->submitRecord($user, $item);
        $this->actingAs($user)->post("/procedure-room/records/{$record->id}/approve");

        $other = $this->makeUser();   // different company entirely
        $this->grant($other, ['B4.8' => ['view', 'create', 'edit', 'approve'], 'B4.9' => ['view']]);
        TenantContext::set($other->company_id, $other->branch_id);

        $this->actingAs($other)->get("/procedure-room/items/{$item->id}/record")->assertNotFound();
        $this->actingAs($other)->post("/procedure-room/items/{$item->id}/record",
            ['doc_type' => 'op_note', 'outcome' => 'x'])->assertNotFound();
        $this->actingAs($other)->post("/procedure-room/records/{$record->id}/approve")->assertNotFound();
        $this->actingAs($other)->get("/procedure-room/records/{$record->id}/print")->assertNotFound();
    }
}
