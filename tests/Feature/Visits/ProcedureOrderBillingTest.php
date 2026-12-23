<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ChargeService;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B5.9↔B9 — the pay-before-room procedure bill: the requisition
 *  posts an invoice with the order (I-4, D-8 snapshot of
 *  procedures.price), the room gate refuses while a patient-papered
 *  bill is unsettled (sponsor-papered settles by claim), and F-3
 *  reverses the charge on cancel — untouched bills die with the
 *  order, per-item withdrawals post credits. */
class ProcedureOrderBillingTest extends TestCase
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

    /** Order through the real endpoint — the bill posts inside it. */
    protected function orderOn(Visit $visit, User $user, array $procs, array $over = []): ProcedureOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", array_merge([
            'priority' => 'routine',
            'procedures' => collect($procs)->map(fn ($p) => is_array($p) ? $p : ['procedure_id' => $p])->all(),
        ], $over))->assertRedirect();

        return ProcedureOrder::latest('id')->first();
    }

    protected function billOf(ProcedureOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)->first();
    }

    /** A legacy order — factory-built, no bill (pre-feature rows). */
    protected function legacyOrderOn(Visit $visit, User $user, array $procs): ProcedureOrder
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $order = ProcedureOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'ordered_by' => $user->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
        foreach ($procs as $id) {
            \App\Models\ProcedureOrderItem::factory()->create([
                'procedure_order_id' => $order->id, 'procedure_id' => $id,
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]);
        }

        return $order->fresh('items');
    }

    public function test_order_posts_a_bill_at_procedure_list_prices(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $p1 = $this->proc($user, ['price' => 20000]);
        $p2 = $this->proc($user, ['price' => 12000.50]);

        $order = $this->orderOn($visit, $user, [$p1->id, ['procedure_id' => $p2->id, 'site' => 'left forearm']]);

        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertSame('patient', $bill->payer);
        $this->assertSame($visit->patient_id, $bill->patient_id);
        $this->assertEquals(32000.50, (float) $bill->total);

        $lines = InvoiceItem::where('invoice_id', $bill->id)->orderBy('id')->get();
        $this->assertCount(2, $lines);
        $this->assertTrue($lines->every(fn ($l) => $l->source_type === 'procedure_order_item'));
        $this->assertEquals(20000.0, (float) $lines[0]->unit_price); // D-8 snapshot
        $this->assertFalse((bool) $lines[0]->price_unresolved);
        $this->assertStringContainsString('(left forearm)', $lines[1]->description);
    }

    public function test_unpriced_procedure_posts_flagged_and_zero_bill_self_settles(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]);
        $visit = $this->consulting($user);

        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => null])->id]);

        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertEquals(0.0, (float) $bill->total);
        $this->assertSame('paid', $bill->status); // self-settled — never gates
        $this->assertTrue((bool) $bill->items->sole()->price_unresolved);
    }

    public function test_room_gate_holds_until_the_bill_is_settled(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $bill = $this->billOf($order);
        $charges = app(ChargeService::class);

        // Unpaid — the room gate refuses.
        try {
            $charges->assertProcedureBillSettled($order);
            $this->fail('gate should have refused an unpaid bill');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        // Part-paid still gates.
        $bill->forceFill(['status' => 'part_paid', 'paid_total' => 100])->save();
        try {
            $charges->assertProcedureBillSettled($order->fresh());
            $this->fail('gate should have refused a part-paid bill');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        // Settled — the room proceeds.
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();
        $charges->assertProcedureBillSettled($order->fresh());
        $this->assertTrue(true);
    }

    public function test_sponsor_papered_bill_never_gates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);

        $this->billOf($order)->forceFill(['payer' => 'sponsor'])->save();

        app(ChargeService::class)->assertProcedureBillSettled($order->fresh());
        $this->assertTrue(true);
    }

    public function test_cancel_order_cancels_an_untouched_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $bill = $this->billOf($order);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        $this->assertSame('cancelled', $bill->fresh()->status);
    }

    public function test_paid_bill_survives_order_cancel_for_the_money_path(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $bill = $this->billOf($order);
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        // B9.7 refund owns the collected money — the bill stays.
        $this->assertSame('paid', $bill->fresh()->status);
    }

    public function test_item_cancel_posts_a_credit_line_on_the_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $p1 = $this->proc($user, ['price' => 20000]);
        $p2 = $this->proc($user, ['price' => 12000]);
        $order = $this->orderOn($visit, $user, [$p1->id, $p2->id]);
        $bill = $this->billOf($order);
        $item = $order->items()->where('procedure_id', $p1->id)->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders/items/{$item->id}/cancel", [
            'reason' => 'duplicate request',
        ])->assertRedirect();

        $bill->refresh();
        $this->assertEquals(12000.0, (float) $bill->total); // 32000 → 12000
        $credit = InvoiceItem::where('invoice_id', $bill->id)
            ->where('source_type', 'procedure_order_item_credit')->sole();
        $this->assertEquals(-20000.0, (float) $credit->total);
        $this->assertSame($item->id, $credit->source_id);

        // A retried cancel is a state error, not a second credit.
        $this->assertSame(3, InvoiceItem::where('invoice_id', $bill->id)->count());
    }

    /** A pre-billing order raises its bill lazily — the same rule as
     *  the legacy lab/imaging orders at their first desk action. */
    public function test_legacy_order_bills_lazily(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]);
        $visit = $this->consulting($user);
        $order = $this->legacyOrderOn($visit, $user, [$this->proc($user, ['price' => 8000])->id]);

        $this->assertNull($this->billOf($order));

        $bill = app(ChargeService::class)->billProcedureOrder($order, $user);

        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertEquals(8000.0, (float) $bill->total);
        // Idempotent — a second raise reuses the same invoice.
        $this->assertSame($bill->id, app(ChargeService::class)->billProcedureOrder($order, $user)->id);
    }
}
