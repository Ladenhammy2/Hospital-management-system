<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\ProcedureOrderItemUsage;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.9 — the procedure sheet: the performed line's printable
 *  operational document. Unlike the record print it needs no signed
 *  version — it exists for lines that stay `done` forever, so the gate
 *  is the performed set (DONE_SET). It carries order + scheduling +
 *  performance + consent/scans + materials + the document pipeline's
 *  position — never record bodies. Behind `B4.9,view`; tenant re-verify
 *  (S-7); the open is audited (U-1). */
class ProcedureSheetTest extends TestCase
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

    public function test_sheet_prints_for_a_done_item_with_materials_and_doc_position(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.9' => ['view']]);
        $item = $this->doneItem($user);

        // A usage receipt on the line — the sheet lists it.
        TenantContext::set($user->company_id, $user->branch_id);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'is_consumable' => true]);
        ProcedureOrderItemUsage::create([
            'procedure_order_item_id' => $item->id, 'drug_id' => $drug->id,
            'qty_used' => 3, 'stock_short' => true,
        ]);

        $this->withoutVite();
        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/sheet")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Procedures/PrintSheet')
                ->where('item.id', $item->id)
                ->where('item.status', 'done')
                ->where('item.perform_note', 'routine close')
                ->has('materials', 1)
                ->where('materials.0.qty_used', 3)
                ->where('materials.0.stock_short', true)
                ->has('documents', 1)
                ->where('documents.0.doc_type', 'op_note')
                ->where('documents.0.status', null)      // not yet recorded
                ->where('documents.0.approved', false)
                ->where('patient.name', fn ($n) => $n !== null));

        // The open is audited under the print key (U-1).
        $this->assertDatabaseHas('audit_entries',
            ['module' => 'procedures', 'page_key' => 'B4.9', 'action' => 'view']);
    }

    public function test_sheet_refuses_before_the_item_is_done(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.9' => ['view']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $order->items()->sole();

        // Ordered — nothing performed yet.
        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/sheet")->assertNotFound();

        // In progress — still nothing to print.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();
        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/sheet")->assertNotFound();
    }

    public function test_sheet_covers_documented_and_approved_lines(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'],
            'B4.8' => ['view', 'create', 'edit', 'approve'], 'B4.8S' => ['approve'], 'B4.9' => ['view']]);
        $item = $this->doneItem($user);

        // Dictate + submit → item documented; the sheet still prints and
        // now shows the document's pipeline position.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/record", [
            'doc_type' => 'op_note', 'outcome' => 'tolerated well',
        ])->assertRedirect();
        $record = $item->fresh()->currentRecord('op_note');
        $this->actingAs($user)->post("/procedure-room/records/{$record->id}/finalize")->assertRedirect();

        $this->withoutVite();
        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/sheet")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('item.status', 'documented')
                ->where('documents.0.status', 'final')
                ->where('documents.0.approved', false));

        // Approve (B4.8S self-override) — the sheet reflects the signed state.
        $this->actingAs($user)->post("/procedure-room/records/{$record->id}/approve")->assertRedirect();
        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/sheet")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('item.status', 'approved')
                ->where('documents.0.status', 'final')
                ->where('documents.0.approved', true));
    }

    public function test_sheet_uses_the_buyer_fallback_for_walk_ins(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create'], 'B4.6' => ['edit'], 'B4.9' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);
        $proc = $this->proc($user, ['price' => 5000]);

        // The B4.7 desk path — an anonymous walk-in order (no file).
        $this->actingAs($user)->post('/procedure-room/walk-in', [
            'buyer_type' => 'walkin',
            'buyer_first_name' => 'Mama', 'buyer_last_name' => 'Nyerere',
            'buyer_age' => 44,
            'buyer_gender_id' => \App\Models\Gender::factory()
                ->create(['company_id' => $user->company_id, 'name' => 'Female'])->id,
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $proc->id]],
        ])->assertRedirect();

        $order = ProcedureOrder::sole();
        Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)
            ->first()->forceFill(['payer' => 'sponsor'])->save();
        $item = $order->items()->sole();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'perform_note' => 'done',
        ])->assertRedirect();

        $this->withoutVite();
        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/sheet")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('patient.walkin', true)
                ->where('patient.name', $order->fresh()->buyer_name)
                ->where('patient.age', '44y'));
    }

    public function test_foreign_tenant_sheet_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.9' => ['view']]);
        $item = $this->doneItem($user);

        $other = $this->makeUser();   // different company entirely
        $this->grant($other, ['B4.9' => ['view']]);
        TenantContext::set($other->company_id, $other->branch_id);

        $this->actingAs($other)->get("/procedure-room/items/{$item->id}/sheet")->assertNotFound();
    }

    public function test_sheet_denied_without_b49_and_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $item = $this->doneItem($user);

        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/sheet")->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.9']);
    }
}
