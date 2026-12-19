<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.9 — procedure order entry: requisitions on the open encounter
 *  (D-2) with site + anesthesia per line, per-line cancel only while
 *  `ordered` (the procedure room owns the line past scheduling),
 *  order-level cancel while pending, and the company/branch scoping
 *  the fulfilment worklist relies on. */
class ProcedureOrderEntryTest extends TestCase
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

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $order = ProcedureOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id, 'ordered_by' => $user->id,
        ]);
        $item = ProcedureOrderItem::factory()->create(['procedure_order_id' => $order->id]);

        $this->actingAs($user)->get('/procedures/search?q=suture')->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine', 'procedures' => [['procedure_id' => $this->proc($user)->id]],
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/items/{$item->id}/cancel")
            ->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel")
            ->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.9']);
    }

    public function test_search_feed_scoped_active_and_matching(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $hit = $this->proc($user, ['name' => 'Wound Suturing']);
        $this->proc($user, ['name' => 'Ear Syringing']);
        $this->proc($user, ['name' => 'Wound Packing Retired', 'active' => false]);

        $this->actingAs($user)->get('/procedures/search?q=wound')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $hit->id);

        $this->actingAs($user)->get('/procedures/search?q=x')->assertJsonCount(0);
    }

    public function test_search_feed_hides_facility_restricted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $other = Branch::factory()->create(['company_id' => $user->company_id]);
        $restricted = $this->proc($user, ['name' => 'Restricted service']);
        $restricted->facilities()->sync([$other->id]);

        $this->actingAs($user)->get('/procedures/search?q=restricted')->assertJsonCount(0);
    }

    public function test_order_and_items_created_atomically_with_site_and_anesthesia(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]);
        $visit = $this->consulting($user);
        $suture = $this->proc($user, ['name' => 'Wound Suturing', 'consent_required' => true]);
        $dress = $this->proc($user, ['name' => 'Dressing Change']);
        $dx = Diagnosis::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id])->id,
            'entered_by' => $user->id,
        ]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'urgent',
            'requested_for' => '2026-12-20',
            'clinical_note' => 'laceration over left forearm, clean edges',
            'procedures' => [
                ['procedure_id' => $suture->id, 'site' => 'left forearm', 'anesthesia' => 'local', 'diagnosis_id' => $dx->id],
                ['procedure_id' => $dress->id],
            ],
        ])->assertRedirect();

        $order = ProcedureOrder::sole();
        $this->assertSame('ordered', $order->status);
        $this->assertSame('urgent', $order->priority);
        $this->assertSame('2026-12-20', $order->requested_for->toDateString());
        $this->assertSame($user->id, $order->ordered_by);          // C-9
        $this->assertNotNull($order->ordered_at);
        $this->assertSame($visit->currentEncounter()->id, $order->encounter_id);

        $items = $order->items;
        $this->assertCount(2, $items);
        $this->assertTrue($items->every(fn ($i) => $i->status === 'ordered'));
        $sutured = $items->firstWhere('procedure_id', $suture->id);
        $this->assertSame('left forearm', $sutured->site);
        $this->assertSame('local', $sutured->anesthesia);
        $this->assertSame($dx->id, $sutured->diagnosis_id);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.9',
            'record_type' => ProcedureOrder::class,
        ]);
    }

    public function test_order_requires_procedures_and_rejects_duplicates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]);
        $visit = $this->consulting($user);
        $p = $this->proc($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine', 'procedures' => [],
        ])->assertSessionHasErrors('procedures');

        // Same procedure at the same site twice is a slip…
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine',
            'procedures' => [
                ['procedure_id' => $p->id, 'site' => 'left arm'],
                ['procedure_id' => $p->id, 'site' => 'Left Arm'],
            ],
        ])->assertSessionHasErrors('procedures');

        // …but two different wounds are two real lines.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine',
            'procedures' => [
                ['procedure_id' => $p->id, 'site' => 'left arm'],
                ['procedure_id' => $p->id, 'site' => 'right leg'],
            ],
        ])->assertRedirect();
        $this->assertSame(2, ProcedureOrder::sole()->items()->count());
    }

    public function test_invalid_anesthesia_and_foreign_procedure_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]);
        $visit = $this->consulting($user);
        $p = $this->proc($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $p->id, 'anesthesia' => 'twilight']],
        ])->assertSessionHasErrors('procedures.0.anesthesia');

        $foreignCompany = Company::factory()->create();
        $foreignProc = Procedure::factory()->create(['company_id' => $foreignCompany->id]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $foreignProc->id]],
        ])->assertSessionHasErrors('procedures.0.procedure_id');

        // A diagnosis living on a different encounter can't be the indication.
        $otherVisit = $this->consulting($user);
        $foreignDx = Diagnosis::factory()->create([
            'encounter_id' => $otherVisit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id])->id,
            'entered_by' => $user->id,
        ]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $p->id, 'diagnosis_id' => $foreignDx->id]],
        ])->assertSessionHasErrors('procedures');
    }

    public function test_item_cancel_only_while_ordered(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user)->id]);
        $item = $order->items()->sole();

        // Scheduled belongs to the room — the doctor's cancel refuses.
        $item->update(['status' => 'scheduled']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');

        $item->update(['status' => 'ordered']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/items/{$item->id}/cancel", [
            'reason' => 'healed enough — no suturing needed',
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('cancelled', $item->status);
        $this->assertSame($user->id, $item->cancelled_by);
        $this->assertSame('healed enough — no suturing needed', $item->cancelled_reason);

        // Second cancel on the same line is a transition violation.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');
    }

    public function test_order_cancel_requires_all_pending(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user)->id, $this->proc($user)->id]);

        // One line in progress → the whole-order cancel refuses.
        $order->items()->first()->update(['status' => 'in_progress']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
        $this->assertSame('ordered', $order->fresh()->status);

        // Back to pending → cancel stamps everything.
        $order->items()->update(['status' => 'ordered']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel", [
            'reason' => 'patient deferred to next visit',
        ])->assertRedirect();

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('patient deferred to next visit', $order->cancelled_reason);
        $this->assertTrue($order->items->every(fn ($i) => $i->status === 'cancelled'));

        // Double-cancel refused.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
    }

    public function test_closed_encounter_freezes_orders(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user)->id]);
        $item = $order->items()->sole();

        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine', 'procedures' => [['procedure_id' => $this->proc($user)->id]],
        ])->assertSessionHasErrors('procedures');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
    }

    public function test_order_and_item_from_another_visit_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);

        $foreign = $this->orderOn($otherVisit, $user, [$this->proc($user)->id]);
        $foreignItem = $foreign->items()->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$foreign->id}/cancel")
            ->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/items/{$foreignItem->id}/cancel")
            ->assertNotFound();
    }

    public function test_cross_branch_order_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['edit']]);
        $other = $this->makeUser(); // different branch, same TEST company
        $this->grant($other, ['B5.9' => ['create']]);

        $visit = $this->consulting($other);
        $order = $this->orderOn($visit, $other, [$this->proc($other)->id]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel")
            ->assertNotFound();
    }

    public function test_chart_payload_carries_the_orders(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.9' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $this->orderOn($visit, $user, [[
            'procedure_id' => $this->proc($user)->id,
            'site' => 'left forearm', 'anesthesia' => 'local',
        ]], ['priority' => 'urgent', 'requested_for' => '2026-12-20']);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.procedure_orders', 1)
                ->where('encounter.procedure_orders.0.status', 'ordered')
                ->where('encounter.procedure_orders.0.priority', 'urgent')
                ->where('encounter.procedure_orders.0.requested_for', '2026-12-20')
                ->has('encounter.procedure_orders.0.items', 1)
                ->where('encounter.procedure_orders.0.items.0.status', 'ordered')
                ->where('encounter.procedure_orders.0.items.0.site', 'left forearm')
                ->where('encounter.procedure_orders.0.items.0.anesthesia', 'local'));
    }
}
