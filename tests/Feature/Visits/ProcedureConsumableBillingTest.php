<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\Procedure;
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

/** B4.10↔B9 — the procedure package: a procedure's billable kit
 *  consumables invoice with it at order time (consult order AND the
 *  walk-in desk), at the drug's resolved price × kit default_qty —
 *  patient-category scoped like the meds bill, D-8 snapshot, unpriced
 *  lines at 0 flagged. Non-billable kit lines are absorbed supplies:
 *  they still deduct from stock at complete but never invoice. A
 *  withdrawn line credits its whole package (F-3). */
class ProcedureConsumableBillingTest extends TestCase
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

    protected function consumable(User $user, array $over = []): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create(array_merge(
            ['company_id' => $user->company_id, 'is_consumable' => true, 'active' => true], $over));
    }

    /** An approved, already-effective price row — resolvable today. */
    protected function priceRow(User $user, Drug $drug, float $price, ?int $categoryId = null): DrugPrice
    {
        return DrugPrice::forceCreate([
            'company_id' => $user->company_id,
            'drug_id' => $drug->id,
            'patient_category_id' => $categoryId,
            'price' => $price,
            'effective_from' => '2020-01-01',
            'status' => 'approved',
            'created_by' => $user->id,
        ]);
    }

    protected function kitLine(Procedure $proc, Drug $drug, float $qty, bool $billable = true): void
    {
        $proc->consumables()->create([
            'drug_id' => $drug->id, 'default_qty' => $qty, 'billable' => $billable,
        ]);
    }

    protected function orderOn(Visit $visit, User $user, array $procs): ProcedureOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine',
            'procedures' => collect($procs)->map(fn ($p) => is_array($p) ? $p : ['procedure_id' => $p])->all(),
        ])->assertRedirect();

        return ProcedureOrder::latest('id')->first();
    }

    protected function billOf(ProcedureOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)->first();
    }

    protected function consumableLines(Invoice $bill): \Illuminate\Support\Collection
    {
        return InvoiceItem::where('invoice_id', $bill->id)
            ->where('source_type', 'procedure_order_item_consumable')->get();
    }

    /** The branch's procedure-type store — the poster is assigned (I-9). */
    protected function procedureStore(User $user): Store
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create([
            'company_id' => $user->company_id,
            'store_type' => 'procedure',
            'active' => true,
        ]);
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    /** Receive stock into a batch so usage legs can FEFO. */
    protected function stockIn(Store $store, Drug $drug, float $qty, User $user): void
    {
        app(PharmacyStockService::class)->receive($store, $drug, [
            'quantity' => $qty,
            'batch_no' => 'B'.fake()->unique()->numberBetween(100, 999),
            'expires_at' => now()->addYear()->toDateString(),
        ], $user);
    }

    /** Run an order's sole item to in_progress (implicit slot; the bill
     *  is re-papered to sponsor so the pay-first gate lets the room in). */
    protected function running(User $user, Procedure $proc): ProcedureOrderItem
    {
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$proc->id]);
        $this->billOf($order)?->forceFill(['payer' => 'sponsor'])->save();
        $item = $order->items()->sole();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();

        return $item->fresh();
    }

    protected function completeWith(ProcedureOrderItem $item, User $user, array $materials): void
    {
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'perform_note' => 'done',
            'materials' => $materials,
        ])->assertRedirect();
    }

    public function test_kit_consumables_bill_with_the_procedure(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['view', 'create']]);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $suture = $this->consumable($user, ['name' => 'Silk Suture']);
        $this->priceRow($user, $gauze, 150);
        $this->priceRow($user, $suture, 800);
        $this->kitLine($proc, $gauze, 2);
        $this->kitLine($proc, $suture, 1);

        $order = $this->orderOn($this->consulting($user), $user, [$proc->id]);
        $bill = $this->billOf($order);
        $item = $order->items()->sole();

        // The package: procedure line + one line per billable kit row.
        $this->assertEquals(5000.0 + 2 * 150 + 1 * 800, (float) $bill->fresh()->total);

        $consumables = $this->consumableLines($bill);
        $this->assertCount(2, $consumables);
        $g = $consumables->firstWhere('unit_price', 150);
        $this->assertNotNull($g);
        $this->assertEquals(2.0, (float) $g->quantity);
        $this->assertEquals(300.0, (float) $g->total);
        $this->assertSame($item->id, $g->source_id);        // keyed to the item — credits follow it
        $this->assertStringContainsString('Gauze Pack', $g->description);
        $this->assertFalse((bool) $g->price_unresolved);
    }

    public function test_non_billable_lines_never_invoice(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['view', 'create']]);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        // Absorbed supply — stock still deducts at complete, but it
        // isn't part of the billed package.
        $this->kitLine($proc, $gauze, 2, billable: false);

        $order = $this->orderOn($this->consulting($user), $user, [$proc->id]);
        $bill = $this->billOf($order);

        $this->assertCount(0, $this->consumableLines($bill));
        $this->assertEquals(5000.0, (float) $bill->fresh()->total);
    }

    public function test_unpriced_consumable_bills_at_zero_flagged(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['view', 'create']]);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);   // no price row
        $this->kitLine($proc, $gauze, 2);

        $order = $this->orderOn($this->consulting($user), $user, [$proc->id]);
        $line = $this->consumableLines($this->billOf($order))->sole();

        $this->assertEquals(0.0, (float) $line->total);
        $this->assertTrue((bool) $line->price_unresolved);
        $this->assertEquals(5000.0, (float) $line->invoice->fresh()->total);
    }

    public function test_patient_category_price_resolves_for_consumables(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);
        $category = PatientCategory::factory()->create(['company_id' => $user->company_id]);
        $proc = $this->proc($user, ['price' => 5000]);
        $implant = $this->consumable($user, ['name' => 'Implant']);
        $this->priceRow($user, $implant, 9000);                     // generic
        $this->priceRow($user, $implant, 7000, $category->id);      // category
        $this->kitLine($proc, $implant, 1);

        $visit = $this->consulting($user);
        $visit->patient->forceFill(['patient_category_id' => $category->id])->save();

        $order = $this->orderOn($visit, $user, [$proc->id]);
        $line = $this->consumableLines($this->billOf($order))->sole();

        // The patient's category price wins — same rule as the meds bill.
        $this->assertEquals(7000.0, (float) $line->unit_price);
    }

    public function test_withdrawn_line_credits_its_whole_package(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['view', 'create', 'edit']]);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        $this->kitLine($proc, $gauze, 2);

        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$proc->id]);
        $bill = $this->billOf($order);
        $item = $order->items()->sole();
        $this->assertEquals(5300.0, (float) $bill->fresh()->total);

        $this->actingAs($user)
            ->post("/visits/{$visit->id}/consult/procedure-orders/items/{$item->id}/cancel",
                ['reason' => 'not needed'])
            ->assertRedirect();

        $bill = $bill->fresh();
        // Procedure + consumable both reversed at billed price (F-3/D-8).
        $this->assertEquals(0.0, (float) $bill->total);
        $credits = InvoiceItem::where('invoice_id', $bill->id)
            ->where('source_type', 'procedure_order_item_credit')->get();
        $this->assertCount(2, $credits);
        $this->assertEquals(-5300.0, (float) $credits->sum('total'));
        $this->assertStringContainsString('Gauze Pack', $credits->pluck('description')->implode(' '));
    }

    public function test_walk_in_desk_bills_the_package_too(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        $this->kitLine($proc, $gauze, 2);

        $this->actingAs($user)->post('/procedure-room/walk-in', [
            'buyer_type' => 'walkin',
            'buyer_first_name' => 'Jane', 'buyer_last_name' => 'Doe',
            'buyer_gender_id' => \App\Models\Gender::factory()
                ->create(['company_id' => $user->company_id, 'name' => 'Female'])->id,
            'buyer_age' => 30,
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $proc->id]],
        ])->assertRedirect();

        $order = ProcedureOrder::sole();
        $bill = $this->billOf($order);

        $this->assertCount(1, $this->consumableLines($bill));
        $this->assertEquals(5300.0, (float) $bill->fresh()->total);
    }

    // ---------- Usage reconciliation — the bill tracks actuals ----------

    public function test_complete_reconciles_the_bill_to_actual_usage(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $suture = $this->consumable($user, ['name' => 'Silk Suture']);
        $this->priceRow($user, $gauze, 150);
        $this->priceRow($user, $suture, 800);
        $this->kitLine($proc, $gauze, 2);    // billed 2 × 150
        $this->kitLine($proc, $suture, 1);   // billed 1 × 800
        $this->stockIn($store, $gauze, 50, $user);
        $this->stockIn($store, $suture, 50, $user);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);
        $this->assertEquals(6100.0, (float) $bill->fresh()->total);

        // A bleed — the room actually used 4 gauze; the suture was as planned.
        $this->completeWith($item, $user, [
            ['drug_id' => $gauze->id, 'qty_used' => 4],
            ['drug_id' => $suture->id, 'qty_used' => 1],
        ]);

        $bill = $bill->fresh();
        $this->assertEquals(6400.0, (float) $bill->total);   // +2 × 150
        $adj = $this->consumableLines($bill)->where('drug_id', $gauze->id);
        $this->assertCount(2, $adj);                          // billed line + delta
        $this->assertEquals(2.0, (float) $adj->last()->quantity);
        $this->assertEquals(150.0, (float) $adj->last()->unit_price);  // snapshot
        $this->assertStringContainsString('usage 2 → 4', $adj->last()->description);
    }

    public function test_underused_billed_consumable_credits_the_difference(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        $this->kitLine($proc, $gauze, 4);    // billed 4 × 150 = 600
        $this->stockIn($store, $gauze, 50, $user);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);

        $this->completeWith($item, $user, [['drug_id' => $gauze->id, 'qty_used' => 2]]);

        $bill = $bill->fresh();
        $this->assertEquals(5300.0, (float) $bill->total);   // 5600 − 300
        $credit = $this->consumableLines($bill)->where('drug_id', $gauze->id)->last();
        $this->assertEquals(-2.0, (float) $credit->quantity);
        $this->assertEquals(-300.0, (float) $credit->total);
    }

    public function test_completing_with_no_materials_credits_the_whole_package(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $suture = $this->consumable($user, ['name' => 'Silk Suture']);
        $this->priceRow($user, $gauze, 150);
        $this->priceRow($user, $suture, 800);
        $this->kitLine($proc, $gauze, 2);
        $this->kitLine($proc, $suture, 1);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);
        $this->assertEquals(6100.0, (float) $bill->fresh()->total);

        // "No consumables used" — every billed package line credits off.
        $this->completeWith($item, $user, []);

        $bill = $bill->fresh();
        $this->assertEquals(5000.0, (float) $bill->total);
        $this->assertEquals(0.0, (float) $this->consumableLines($bill)->sum('total'));
    }

    public function test_ad_hoc_consumable_usage_bills_itself(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);          // no kit at all
        $swab = $this->consumable($user, ['name' => 'Alcohol Swab']);
        $this->priceRow($user, $swab, 70);
        $this->stockIn($store, $swab, 50, $user);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);
        $this->assertEquals(5000.0, (float) $bill->fresh()->total);

        $this->completeWith($item, $user, [['drug_id' => $swab->id, 'qty_used' => 3]]);

        $bill = $bill->fresh();
        $this->assertEquals(5210.0, (float) $bill->total);     // +3 × 70
        $line = $this->consumableLines($bill)->sole();
        $this->assertSame($swab->id, (int) $line->drug_id);
        $this->assertEquals(3.0, (float) $line->quantity);
    }

    public function test_absorbed_kit_line_used_but_never_bills(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        $this->kitLine($proc, $gauze, 4, billable: false);     // absorbed supply
        $this->stockIn($store, $gauze, 50, $user);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);

        $this->completeWith($item, $user, [['drug_id' => $gauze->id, 'qty_used' => 4]]);

        // Stock deducted, invoice untouched — the flag says "absorbed".
        $bill = $bill->fresh();
        $this->assertEquals(5000.0, (float) $bill->total);
        $this->assertCount(0, $this->consumableLines($bill));
        $this->assertSame(4.0, (float) $item->usages()->sole()->qty_used);
    }

    public function test_record_desk_correction_re_reconciles_the_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit'], 'B4.10' => ['edit']]);
        $store = $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        $this->kitLine($proc, $gauze, 2);
        $this->stockIn($store, $gauze, 50, $user);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);

        // Complete says 4 used → net billed becomes 4 × 150.
        $this->completeWith($item, $user, [['drug_id' => $gauze->id, 'qty_used' => 4]]);
        $this->assertEquals(5600.0, (float) $bill->fresh()->total);

        // The record desk corrects down to 3 → another signed delta.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/materials", [
            'materials' => [['drug_id' => $gauze->id, 'qty_used' => 3]],
        ])->assertRedirect();

        $bill = $bill->fresh();
        $this->assertEquals(5450.0, (float) $bill->total);     // net 3 × 150
        $this->assertEquals(3.0, (float) $this->consumableLines($bill)
            ->where('drug_id', $gauze->id)->sum('quantity'));
    }

    public function test_debit_reopens_a_paid_invoices_balance(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        $this->kitLine($proc, $gauze, 2);
        $this->stockIn($store, $gauze, 50, $user);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);
        // The room ran on a settled bill — sponsor re-paper to patient
        // + simulate full collection.
        $bill->forceFill(['payer' => 'patient', 'paid_total' => $bill->total, 'status' => 'paid'])->save();

        $this->completeWith($item, $user, [['drug_id' => $gauze->id, 'qty_used' => 4]]);

        $bill = $bill->fresh();
        $this->assertEquals(5600.0, (float) $bill->total);
        $this->assertSame('part_paid', $bill->status);          // 300 back open
        $this->assertEquals(300.0, $bill->balanceDue());
    }

    public function test_credit_on_a_paid_invoice_leaves_a_refundable_balance(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $store = $this->procedureStore($user);
        $proc = $this->proc($user, ['price' => 5000]);
        $gauze = $this->consumable($user, ['name' => 'Gauze Pack']);
        $this->priceRow($user, $gauze, 150);
        $this->kitLine($proc, $gauze, 4);
        $this->stockIn($store, $gauze, 50, $user);

        $item = $this->running($user, $proc);
        $bill = $this->billOf($item->order);
        $bill->forceFill(['payer' => 'patient', 'paid_total' => $bill->total, 'status' => 'paid'])->save();

        $this->completeWith($item, $user, [['drug_id' => $gauze->id, 'qty_used' => 1]]);

        $bill = $bill->fresh();
        $this->assertEquals(5150.0, (float) $bill->total);      // 5600 − 450
        $this->assertSame('paid', $bill->status);               // overpaid — B9.7 refunds
        $this->assertEquals(-450.0, $bill->balanceDue());
    }
}
