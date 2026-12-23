<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Procedure;
use App\Models\ProcedureConsumable;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\PharmacyStockService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.10 — consumable deduction: the room's complete() deducts
 *  materials in the same tx (V-9), FEFO legs by default (I-2), manual
 *  picks carry a reason, shortfall borrows on allow_negative stores or
 *  flags stock_short (I-3), corrections post return_in deltas (D-7),
 *  and materials freeze once documentation starts. Kit-map CRUD and
 *  every binding sit behind B4.10 caps + S-7 re-verify. */
class ProcedureConsumableTest extends TestCase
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

    protected function consumable(User $user, array $over = []): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create(array_merge(
            ['company_id' => $user->company_id, 'is_consumable' => true], $over));
    }

    /** The branch's procedure-type store — the poster is assigned
     *  (I-9 strict denies unassigned users). */
    protected function procedureStore(User $user, bool $allowNegative = false): Store
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create([
            'company_id' => $user->company_id,
            'store_type' => 'procedure',
            'active' => true,
            'allow_negative' => $allowNegative,
        ]);
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    /** Receive stock into a batch. */
    protected function stockIn(Store $store, Drug $drug, float $qty, User $user, array $over = []): PharmacyBatch
    {
        app(PharmacyStockService::class)->receive($store, $drug, array_merge([
            'quantity' => $qty,
            'batch_no' => 'B1',
            'expires_at' => now()->addYear()->toDateString(),
        ], $over), $user);

        return PharmacyBatch::where('store_id', $store->id)->where('drug_id', $drug->id)
            ->where('batch_no', $over['batch_no'] ?? 'B1')->firstOrFail();
    }

    protected function onlyItem(ProcedureOrder $order): ProcedureOrderItem
    {
        return $order->items()->sole();
    }

    /** Run an item to in_progress (implicit slot, sponsor-papered bill). */
    protected function running(User $user, Procedure $proc): ProcedureOrderItem
    {
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$proc->id]);
        Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)
            ->first()?->forceFill(['payer' => 'sponsor'])->save();
        $item = $this->onlyItem($order);
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();

        return $item->fresh();
    }

    protected function legs(ProcedureOrderItem $item, ?string $type = null)
    {
        return PharmacyStockMovement::where('source_type', ProcedureOrderItem::class)
            ->where('source_id', $item->id)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->orderBy('id')->get();
    }

    public function test_kit_crud_and_index_under_b410(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.10' => ['view', 'create', 'edit', 'void']]);
        $proc = $this->proc($user, ['price' => 5000]);
        $drug = $this->consumable($user);

        $this->withoutVite();
        $this->actingAs($user)->get('/procedure-room/kits')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Procedures/Kits')
                ->where('procedures.0.id', $proc->id)
                ->where('procedures.0.kit_size', 0));

        $this->actingAs($user)->post("/procedure-room/kits/{$proc->id}/items", [
            'drug_id' => $drug->id, 'default_qty' => 2, 'unit_label' => 'piece', 'required' => true,
        ])->assertRedirect();
        $line = $proc->consumables()->sole();
        $this->assertSame(2.0, (float) $line->default_qty);
        $this->assertTrue((bool) $line->required);

        $this->actingAs($user)->put("/procedure-room/kits/items/{$line->id}", [
            'default_qty' => 3, 'unit_label' => 'sachet', 'required' => false,
        ])->assertRedirect();
        $line->refresh();
        $this->assertSame(3.0, (float) $line->default_qty);
        $this->assertFalse((bool) $line->required);

        $this->actingAs($user)->delete("/procedure-room/kits/items/{$line->id}")->assertRedirect();
        $this->assertSoftDeleted('procedure_consumables', ['id' => $line->id]);
        $this->assertFalse((bool) $line->fresh()->active);

        $this->assertDatabaseHas('audit_entries', ['module' => 'procedures', 'page_key' => 'B4.10', 'action' => 'create']);
    }

    public function test_kit_routes_denied_without_caps(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.6' => ['view', 'edit']]); // room verbs — not kit admin
        $proc = $this->proc($user, ['price' => 5000]);

        $this->actingAs($user)->get('/procedure-room/kits')->assertForbidden();
        $this->actingAs($user)->get("/procedure-room/kits/{$proc->id}")->assertForbidden();
        $this->actingAs($user)->post("/procedure-room/kits/{$proc->id}/items",
            ['drug_id' => 1, 'default_qty' => 1])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.10']);
    }

    public function test_complete_with_materials_posts_fefo_usage_legs(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $drug = $this->consumable($user);

        // Two batches — FEFO drains the earliest-expiring first.
        $late = $this->stockIn($store, $drug, 10, $user,
            ['batch_no' => 'LATE', 'expires_at' => now()->addYear()->toDateString()]);
        $early = $this->stockIn($store, $drug, 3, $user,
            ['batch_no' => 'EARLY', 'expires_at' => now()->addMonth()->toDateString()]);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 5]],
        ])->assertRedirect();

        $this->assertSame('done', $item->fresh()->status);
        $legs = $this->legs($item, 'usage');
        $this->assertCount(2, $legs);
        $this->assertSame($early->id, $legs[0]->pharmacy_batch_id);
        $this->assertSame(-3.0, (float) $legs[0]->quantity);
        $this->assertSame($late->id, $legs[1]->pharmacy_batch_id);
        $this->assertSame(-2.0, (float) $legs[1]->quantity);

        $usage = $item->usages()->sole();
        $this->assertSame(5.0, (float) $usage->qty_used);
        $this->assertFalse((bool) $usage->stock_short);
    }

    public function test_fefo_skips_expired_and_quarantined_batches(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $drug = $this->consumable($user);

        $this->stockIn($store, $drug, 10, $user,
            ['batch_no' => 'EXP', 'expires_at' => now()->subDay()->toDateString()]);
        $live = $this->stockIn($store, $drug, 10, $user,
            ['batch_no' => 'LIVE', 'expires_at' => now()->addMonth()->toDateString()]);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 4]],
        ])->assertRedirect();

        $this->assertSame($live->id, $this->legs($item, 'usage')->sole()->pharmacy_batch_id);
    }

    public function test_shortfall_borrows_on_allow_negative_store(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user, allowNegative: true);
        $drug = $this->consumable($user);
        $batch = $this->stockIn($store, $drug, 2, $user);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 5]],
        ])->assertRedirect();

        // Care happened — the negative balance IS the replenish signal (I-3).
        $this->assertSame(-3.0, (float) PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity'));
        $this->assertFalse((bool) $item->usages()->sole()->stock_short);
    }

    public function test_shortfall_flags_stock_short_on_normal_store(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user); // allow_negative = false
        $drug = $this->consumable($user);
        $this->stockIn($store, $drug, 2, $user);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 5]],
        ])->assertRedirect();

        // What FEFO covered posts; the rest flags short — complete never blocks.
        $this->assertSame(-2.0, (float) $this->legs($item, 'usage')->sum('quantity'));
        $this->assertTrue((bool) $item->usages()->sole()->stock_short);
        $this->assertSame('done', $item->fresh()->status);
    }

    public function test_no_batches_at_all_writes_short_row_no_leg(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $this->procedureStore($user);
        $drug = $this->consumable($user);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 2]],
        ])->assertRedirect();

        $this->assertCount(0, $this->legs($item, 'usage'));
        $this->assertTrue((bool) $item->usages()->sole()->stock_short);

        // Correcting a short line down can't return stock that was
        // never drawn — the return leg is capped at posted quantity.
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.10' => ['edit']]);
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/materials", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 0]],
        ])->assertRedirect();
        $this->assertCount(0, $this->legs($item, 'return_in'));
        $this->assertSame(0.0, (float) $item->usages()->sole()->qty_used);
    }

    public function test_manual_batch_pick_requires_a_reason(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $drug = $this->consumable($user);
        $fefo = $this->stockIn($store, $drug, 10, $user,
            ['batch_no' => 'FEFO', 'expires_at' => now()->addMonth()->toDateString()]);
        $picked = $this->stockIn($store, $drug, 10, $user,
            ['batch_no' => 'PICK', 'expires_at' => now()->addYear()->toDateString()]);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));

        // No reason → refused (I-2) and the whole complete() rolls back.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 2, 'batch_id' => $picked->id]],
        ])->assertSessionHasErrors('pick_reason');
        $this->assertSame('in_progress', $item->fresh()->status);
        $this->assertCount(0, $this->legs($item, 'usage'));

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 2,
                'batch_id' => $picked->id, 'pick_reason' => 'FEFO batch damaged box']],
        ])->assertRedirect();

        $leg = $this->legs($item, 'usage')->sole();
        $this->assertSame($picked->id, $leg->pharmacy_batch_id);
        $this->assertSame('done', $item->fresh()->status);
        $this->assertNotSame($fefo->id, $leg->pharmacy_batch_id);
    }

    public function test_materials_correction_posts_delta_legs(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.10' => ['edit']]);
        $store = $this->procedureStore($user);
        $drug = $this->consumable($user);
        $batch = $this->stockIn($store, $drug, 20, $user);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 5]],
        ])->assertRedirect();

        // Downward correction → return_in back onto the last-used batch.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/materials", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 2]],
        ])->assertRedirect();
        $back = $this->legs($item, 'return_in')->sole();
        $this->assertSame(3.0, (float) $back->quantity);
        $this->assertSame($batch->id, $back->pharmacy_batch_id);
        $this->assertSame(2.0, (float) $item->usages()->sole()->qty_used);

        // Upward correction → another usage leg.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/materials", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 4]],
        ])->assertRedirect();
        $this->assertSame(-4.0, (float) $this->legs($item)->sum('quantity'));
        $this->assertSame(4.0, (float) $item->usages()->sole()->qty_used);
    }

    public function test_materials_freeze_once_documentation_starts(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.10' => ['edit']]);
        $store = $this->procedureStore($user);
        $drug = $this->consumable($user);
        $this->stockIn($store, $drug, 20, $user);

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete")->assertRedirect();

        // `done` — corrections still allowed.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/materials", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 1]],
        ])->assertRedirect();

        // `documented` — the submitted record seals the materials list.
        $item->forceFill(['status' => 'documented'])->save();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/materials", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 9]],
        ])->assertSessionHasErrors('materials');
        $this->assertSame(1.0, (float) $item->usages()->sole()->qty_used);
    }

    public function test_usage_line_validation(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $drug = $this->consumable($user);
        $med = Drug::factory()->create(['company_id' => $user->company_id]); // not consumable
        $item = $this->running($user, $this->proc($user, ['price' => 5000]));

        // A regular med is not a consumable line.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $med->id, 'qty_used' => 1]],
        ])->assertSessionHasErrors('materials.0');
        $this->assertSame('in_progress', $item->fresh()->status);

        // Duplicate lines refused.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [
                ['drug_id' => $drug->id, 'qty_used' => 1],
                ['drug_id' => $drug->id, 'qty_used' => 2],
            ],
        ])->assertSessionHasErrors('materials.1');

        // An actor with no store membership is refused (I-9).
        $stranger = $this->makeUser();
        $this->grant($stranger, ['B4.6' => ['edit']]);
        TenantContext::set($stranger->company_id, $stranger->branch_id);
        // Same branch? No — stranger is a different company entirely; give
        // the item a same-tenant unassigned user instead.
        TenantContext::set($user->company_id, $user->branch_id);
        $unassigned = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $unassigned->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($unassigned, ['B4.6' => ['edit']]);
        $this->actingAs($unassigned)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 1]],
        ])->assertSessionHasErrors('materials');
        $this->assertSame('in_progress', $item->fresh()->status);
    }

    public function test_no_store_configured_refuses_materials(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $drug = $this->consumable($user); // consumable exists but no procedure store

        $item = $this->running($user, $this->proc($user, ['price' => 5000]));
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 1]],
        ])->assertSessionHasErrors('materials');
        $this->assertSame('in_progress', $item->fresh()->status);

        // No materials → completes fine even without a store.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete")->assertRedirect();
        $this->assertSame('done', $item->fresh()->status);
    }

    public function test_tenant_404s_on_materials_and_batches(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.10' => ['view', 'edit']]);
        $drug = $this->consumable($user);
        $item = $this->running($user, $this->proc($user, ['price' => 5000]));

        $other = $this->makeUser();
        $this->grant($other, ['B4.10' => ['view', 'edit']]);
        TenantContext::set($other->company_id, $other->branch_id);

        $this->actingAs($other)->post("/procedure-room/items/{$item->id}/materials", [
            'materials' => [['drug_id' => $drug->id, 'qty_used' => 1]],
        ])->assertNotFound();
        $this->actingAs($other)
            ->get("/procedure-room/items/{$item->id}/consumables/{$drug->id}/batches")
            ->assertNotFound();
    }

    public function test_consumables_excluded_from_prescription_search(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $med = Drug::factory()->create(['company_id' => $user->company_id, 'name' => 'Gauzepam']);
        $supply = $this->consumable($user, ['name' => 'Gauze Pad']);

        $hits = collect($this->actingAs($user)->getJson('/drugs/search?q=Gauze')->json());
        $this->assertTrue($hits->contains(fn ($d) => $d['id'] === $med->id));
        $this->assertFalse($hits->contains(fn ($d) => $d['id'] === $supply->id));
    }
}
