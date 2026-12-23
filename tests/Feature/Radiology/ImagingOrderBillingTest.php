<?php

namespace Tests\Feature\Radiology;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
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

/** B5.8↔B9 — the pay-before-imaging bill: the requisition posts an
 *  invoice with the order (I-4, D-8 snapshot of imaging_tests.price),
 *  the desk can neither book nor run a study while a patient-papered
 *  bill is unsettled, and F-3 reverses the charge on cancel —
 *  untouched bills die with the order, per-item withdrawals post
 *  credits. Same contract as the lab pay-before-collect gate. */
class ImagingOrderBillingTest extends TestCase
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

    protected function study(User $user, array $over = []): ImagingTest
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ImagingTest::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    /** Order through the real endpoint — the bill posts inside it. */
    protected function orderOn(Visit $visit, User $user, array $tests, array $over = []): ImagingOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", array_merge([
            'priority' => 'routine',
            'tests' => collect($tests)->map(fn ($t) => is_array($t) ? $t : ['imaging_test_id' => $t])->all(),
        ], $over))->assertRedirect();

        return ImagingOrder::latest('id')->first();
    }

    protected function billOf(ImagingOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'imaging_order')->where('source_id', $order->id)->first();
    }

    /** A legacy order — factory-built, no bill (pre-feature rows). */
    protected function legacyOrderOn(Visit $visit, User $user, array $tests): ImagingOrder
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $order = ImagingOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'ordered_by' => $user->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
        foreach ($tests as $t) {
            ImagingOrderItem::factory()->create(array_merge([
                'imaging_order_id' => $order->id,
                'company_id' => $user->company_id,
                'branch_id' => $user->branch_id,
            ], is_array($t) ? $t : ['imaging_test_id' => $t]));
        }

        return $order->fresh('items');
    }

    protected function schedule(ImagingOrderItem $item): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->actor)->post("/radiology/items/{$item->id}/schedule", [
            'scheduled_for' => now()->addHour()->format('Y-m-d H:i'),
        ]);
    }

    protected function perform(ImagingOrderItem $item): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->actor)->post("/radiology/items/{$item->id}/perform", []);
    }

    protected User $actor;

    public function test_order_posts_a_bill_at_list_prices(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $s1 = $this->study($user, ['price' => 25000]);
        $s2 = $this->study($user, ['price' => 35000.50]);

        $order = $this->orderOn($visit, $user, [$s1->id, ['imaging_test_id' => $s2->id, 'side' => 'left']]);

        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertSame('patient', $bill->payer);
        $this->assertSame($visit->patient_id, $bill->patient_id);
        $this->assertEquals(60000.50, (float) $bill->total);

        $lines = InvoiceItem::where('invoice_id', $bill->id)->orderBy('id')->get();
        $this->assertCount(2, $lines);
        $this->assertTrue($lines->every(fn ($l) => $l->source_type === 'imaging_order_item'));
        $this->assertEquals(25000.0, (float) $lines[0]->unit_price); // D-8 snapshot
        $this->assertFalse((bool) $lines[0]->price_unresolved);
        // The side keeps a left knee and a right knee readable.
        $this->assertStringEndsWith('(left)', $lines[1]->description);
    }

    public function test_unpriced_study_posts_flagged_and_zero_bill_self_settles(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create']]);
        $visit = $this->consulting($user);

        $order = $this->orderOn($visit, $user, [$this->study($user, ['price' => null])->id]);

        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertEquals(0.0, (float) $bill->total);
        $this->assertSame('paid', $bill->status); // self-settled — never gates
        $this->assertTrue((bool) $bill->items->sole()->price_unresolved);
    }

    public function test_schedule_and_perform_gated_until_the_bill_is_settled(): void
    {
        $this->actor = $this->makeUser();
        $this->grant($this->actor, ['B5.8' => ['create'], 'B7.2' => ['edit']]);
        $visit = $this->consulting($this->actor);
        $order = $this->orderOn($visit, $this->actor, [$this->study($this->actor, ['price' => 500])->id]);
        $bill = $this->billOf($order);
        $item = $order->items->sole();

        // Unpaid — neither a booking nor a walk-in run can start.
        $this->schedule($item)->assertSessionHasErrors('payment');
        $this->perform($item)->assertSessionHasErrors('payment');
        $this->assertSame('ordered', $item->fresh()->status);

        // Part-paid still gates.
        $bill->forceFill(['status' => 'part_paid', 'paid_total' => 100])->save();
        $this->schedule($item)->assertSessionHasErrors('payment');

        // Settled — the desk works it.
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();
        $this->schedule($item)->assertRedirect();
        $this->assertSame('scheduled', $item->fresh()->status);
        $this->perform($item)->assertRedirect();
        $this->assertSame('performed', $item->fresh()->status);
    }

    public function test_sponsor_papered_bill_never_gates(): void
    {
        $this->actor = $this->makeUser();
        $this->grant($this->actor, ['B5.8' => ['create'], 'B7.2' => ['edit']]);
        $visit = $this->consulting($this->actor);
        $order = $this->orderOn($visit, $this->actor, [$this->study($this->actor, ['price' => 500])->id]);

        $this->billOf($order)->forceFill(['payer' => 'sponsor'])->save();

        $this->perform($order->items->sole())->assertRedirect();
        $this->assertSame('performed', $order->items->sole()->fresh()->status);
    }

    public function test_cancel_order_cancels_an_untouched_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->study($user, ['price' => 500])->id]);
        $bill = $this->billOf($order);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        $this->assertSame('cancelled', $bill->fresh()->status);
    }

    public function test_paid_bill_survives_order_cancel_for_the_money_path(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->study($user, ['price' => 500])->id]);
        $bill = $this->billOf($order);
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        // B9.7 refund owns the collected money — the bill stays.
        $this->assertSame('paid', $bill->fresh()->status);
    }

    public function test_item_cancel_posts_a_credit_line_on_the_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $s1 = $this->study($user, ['price' => 350]);
        $s2 = $this->study($user, ['price' => 200]);
        $order = $this->orderOn($visit, $user, [$s1->id, $s2->id]);
        $bill = $this->billOf($order);
        $item = $order->items()->where('imaging_test_id', $s1->id)->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$item->id}/cancel", [
            'reason' => 'duplicate request',
        ])->assertRedirect();

        $bill->refresh();
        $this->assertEquals(200.0, (float) $bill->total); // 550 → 200
        $credit = InvoiceItem::where('invoice_id', $bill->id)
            ->where('source_type', 'imaging_order_item_credit')->sole();
        $this->assertEquals(-350.0, (float) $credit->total);
        $this->assertSame($item->id, $credit->source_id);

        // A retried cancel is a state error, not a second credit.
        $this->assertSame(3, InvoiceItem::where('invoice_id', $bill->id)->count());
    }

    public function test_last_item_cancel_cancels_the_untouched_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->study($user, ['price' => 500])->id]);
        $bill = $this->billOf($order);
        $item = $order->items->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$item->id}/cancel")
            ->assertRedirect();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $bill->fresh()->status);
        $this->assertSame(0, InvoiceItem::where('invoice_id', $bill->id)
            ->where('source_type', 'imaging_order_item_credit')->count());
    }

    /** A pre-billing order raises its bill lazily at the first desk
     *  action — outside the schedule transaction so the payable
     *  invoice survives the gate's refusal (same rule as a legacy
     *  lab order at first draw). */
    public function test_legacy_order_bills_at_first_schedule_attempt(): void
    {
        $this->actor = $this->makeUser();
        $this->grant($this->actor, ['B7.2' => ['edit']]);
        $visit = $this->consulting($this->actor);
        $order = $this->legacyOrderOn($visit, $this->actor,
            [$this->study($this->actor, ['price' => 700])->id]);

        $this->assertNull($this->billOf($order));

        $this->schedule($order->items->sole())->assertSessionHasErrors('payment');

        // The refusal left the payable bill standing.
        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertEquals(700.0, (float) $bill->total);
        $this->assertSame('ordered', $order->items->sole()->fresh()->status);
    }
}
