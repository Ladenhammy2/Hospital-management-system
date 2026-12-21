<?php

namespace Tests\Feature\Laboratory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\LabSample;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.7↔B9 — the pay-before-collect lab bill: the requisition posts
 *  an invoice with the order (I-4, D-8 snapshot of lab_tests.price),
 *  no tube can be drawn while a patient-papered bill is unsettled,
 *  and F-3 reverses the charge on cancel — untouched bills die with
 *  the order, per-item withdrawals post credits. */
class LabOrderBillingTest extends TestCase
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

    protected function test(User $user, array $over = []): LabTest
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return LabTest::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    /** Order through the real endpoint — the bill posts inside it. */
    protected function orderOn(Visit $visit, User $user, array $testIds, array $over = []): LabOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", array_merge([
            'priority' => 'routine',
            'tests' => collect($testIds)->map(fn ($id) => ['lab_test_id' => $id])->all(),
        ], $over))->assertRedirect();

        return LabOrder::latest('id')->first();
    }

    protected function billOf(LabOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'lab_order')->where('source_id', $order->id)->first();
    }

    /** A legacy order — factory-built, no bill (pre-feature rows). */
    protected function legacyOrderOn(Visit $visit, User $user, array $testIds): LabOrder
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $order = LabOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'ordered_by' => $user->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
        foreach ($testIds as $id) {
            \App\Models\LabOrderItem::factory()->create([
                'lab_order_id' => $order->id, 'lab_test_id' => $id,
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]);
        }

        return $order->fresh('items');
    }

    public function test_order_posts_a_bill_at_test_list_prices(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $t1 = $this->test($user, ['price' => 350]);
        $t2 = $this->test($user, ['price' => 150.50]);

        $order = $this->orderOn($visit, $user, [$t1->id, $t2->id]);

        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertSame('patient', $bill->payer);
        $this->assertSame($visit->patient_id, $bill->patient_id);
        $this->assertEquals(500.50, (float) $bill->total);

        $lines = InvoiceItem::where('invoice_id', $bill->id)->orderBy('id')->get();
        $this->assertCount(2, $lines);
        $this->assertTrue($lines->every(fn ($l) => $l->source_type === 'lab_order_item'));
        $this->assertEquals(350.0, (float) $lines[0]->unit_price); // D-8 snapshot
        $this->assertFalse((bool) $lines[0]->price_unresolved);
    }

    public function test_unpriced_test_posts_flagged_and_zero_bill_self_settles(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create']]);
        $visit = $this->consulting($user);

        $order = $this->orderOn($visit, $user, [$this->test($user, ['price' => null])->id]);

        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertEquals(0.0, (float) $bill->total);
        $this->assertSame('paid', $bill->status); // self-settled — never gates
        $this->assertTrue((bool) $bill->items->sole()->price_unresolved);
    }

    public function test_collect_gated_until_the_bill_is_settled(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create'], 'B6.2' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user, ['price' => 500])->id]);
        $bill = $this->billOf($order);

        // Unpaid — the draw refuses with the gate message.
        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => $order->items->pluck('id')->all(),
        ])->assertSessionHasErrors('payment');
        $this->assertSame(0, LabSample::count());

        // Part-paid still gates.
        $bill->forceFill(['status' => 'part_paid', 'paid_total' => 100])->save();
        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => $order->items->pluck('id')->all(),
        ])->assertSessionHasErrors('payment');

        // Settled — the draw runs.
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();
        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => $order->items->pluck('id')->all(),
        ])->assertRedirect();
        $this->assertSame(1, LabSample::count());
    }

    public function test_sponsor_papered_bill_never_gates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create'], 'B6.2' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user, ['price' => 500])->id]);

        $this->billOf($order)->forceFill(['payer' => 'sponsor'])->save();

        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => $order->items->pluck('id')->all(),
        ])->assertRedirect();
        $this->assertSame(1, LabSample::count());
    }

    public function test_cancel_order_cancels_an_untouched_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user, ['price' => 500])->id]);
        $bill = $this->billOf($order);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        $this->assertSame('cancelled', $bill->fresh()->status);
    }

    public function test_paid_bill_survives_order_cancel_for_the_money_path(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user, ['price' => 500])->id]);
        $bill = $this->billOf($order);
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        // B9.7 refund owns the collected money — the bill stays.
        $this->assertSame('paid', $bill->fresh()->status);
    }

    public function test_item_cancel_posts_a_credit_line_on_the_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $t1 = $this->test($user, ['price' => 350]);
        $t2 = $this->test($user, ['price' => 200]);
        $order = $this->orderOn($visit, $user, [$t1->id, $t2->id]);
        $bill = $this->billOf($order);
        $item = $order->items()->where('lab_test_id', $t1->id)->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$item->id}/cancel", [
            'reason' => 'duplicate request',
        ])->assertRedirect();

        $bill->refresh();
        $this->assertEquals(200.0, (float) $bill->total); // 550 → 200
        $credit = InvoiceItem::where('invoice_id', $bill->id)
            ->where('source_type', 'lab_order_item_credit')->sole();
        $this->assertEquals(-350.0, (float) $credit->total);
        $this->assertSame($item->id, $credit->source_id);

        // A retried cancel is a state error, not a second credit.
        $this->assertSame(3, InvoiceItem::where('invoice_id', $bill->id)->count());
    }

    public function test_last_item_cancel_cancels_the_untouched_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user, ['price' => 500])->id]);
        $bill = $this->billOf($order);
        $item = $order->items->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$item->id}/cancel")
            ->assertRedirect();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $bill->fresh()->status);
        $this->assertSame(0, InvoiceItem::where('invoice_id', $bill->id)
            ->where('source_type', 'lab_order_item_credit')->count());
    }

    /** A pre-billing order raises its bill lazily at the first draw —
     *  outside the collect transaction so the payable invoice survives
     *  the gate's refusal (same rule as the legacy Rx at dispensing). */
    public function test_legacy_order_bills_at_first_collect_attempt(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->legacyOrderOn($visit, $user, [$this->test($user, ['price' => 700])->id]);

        $this->assertNull($this->billOf($order));

        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => $order->items->pluck('id')->all(),
        ])->assertSessionHasErrors('payment');

        // The refusal left the payable bill standing.
        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertEquals(700.0, (float) $bill->total);
        $this->assertSame(0, LabSample::count());
    }

    public function test_restricted_test_masks_its_invoice_description(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create']]);
        $visit = $this->consulting($user);
        $test = $this->test($user, ['price' => 900, 'restricted' => true]);

        $order = $this->orderOn($visit, $user, [$test->id]);

        // S-9 — the cashier's screen never carries the test identity.
        $this->assertSame('Restricted test', $this->billOf($order)->items->sole()->description);
    }
}
