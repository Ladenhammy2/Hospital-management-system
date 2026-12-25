<?php

namespace Tests\Feature\Billing;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DiscountType;
use App\Models\Invoice;
use App\Models\InvoiceDiscount;
use App\Models\Patient;
use App\Models\Refund;
use App\Models\RefundReason;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\WaiverReason;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A9.9 + A9.10 + A9.16 — the three billing reason masters that feed the
 *  discount dialog (by kind) and the B9.7 refund dialog (I-5).
 *  `requires_approval` on waiver reasons is forward config only — the
 *  Z-4 two-person flow already gates every discount/waiver today. */
class ReasonMastersTest extends TestCase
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
        $user->refresh();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'STAFF',
            'name' => 'Staff dependant',
            'description' => 'Staff/family courtesy discount',
            'display_order' => 1,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    protected function openInvoice(User $user, float $total = 200): Invoice
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        return Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-T'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'status' => 'unpaid',
            'total' => $total,
            'paid_total' => 0,
            'source_type' => 'manual',
        ]);
    }

    // ---------------- gating ----------------

    public function test_guests_are_redirected_for_all_three(): void
    {
        $this->get('/masters/discount-types')->assertRedirect('/login');
        $this->get('/masters/waiver-reasons')->assertRedirect('/login');
        $this->get('/masters/refund-reasons')->assertRedirect('/login');
    }

    public function test_each_page_denies_without_its_own_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/masters/discount-types')->assertForbidden();
        $this->actingAs($user)->get('/masters/waiver-reasons')->assertForbidden();
        $this->actingAs($user)->get('/masters/refund-reasons')->assertForbidden();
        $this->actingAs($user)->post('/masters/discount-types', $this->payload())->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A9.9']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A9.10']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A9.16']);
    }

    public function test_permissions_do_not_cross_gates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.9' => ['view']]);

        $this->actingAs($user)->get('/masters/discount-types')->assertOk();
        $this->actingAs($user)->get('/masters/waiver-reasons')->assertForbidden();
        $this->actingAs($user)->get('/masters/refund-reasons')->assertForbidden();
    }

    // ---------------- CRUD + audit ----------------

    public function test_discount_type_crud_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.9' => ['view', 'create', 'edit', 'void']]);

        $this->actingAs($user)->post('/masters/discount-types', $this->payload())
            ->assertSessionHasNoErrors();

        $type = DiscountType::where('code', 'STAFF')->firstOrFail();
        $this->assertSame($user->company_id, $type->company_id);
        $this->assertSame($user->id, $type->created_by);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A9.9']);

        $this->actingAs($user)->put("/masters/discount-types/{$type->id}",
            $this->payload(['name' => 'Staff + dependants']))->assertSessionHasNoErrors();
        $this->assertSame('Staff + dependants', $type->fresh()->name);
        $this->assertDatabaseHas('audit_entries', ['action' => 'update', 'page_key' => 'A9.9']);

        $this->actingAs($user)->patch("/masters/discount-types/{$type->id}/status", ['active' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse((bool) $type->fresh()->active);
    }

    public function test_waiver_reason_carries_requires_approval(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.10' => ['view', 'create']]);

        $this->actingAs($user)->post('/masters/waiver-reasons',
            $this->payload(['requires_approval' => false]))->assertSessionHasNoErrors();
        $this->assertFalse((bool) WaiverReason::where('code', 'STAFF')->firstOrFail()->requires_approval);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A9.10']);
    }

    public function test_reasons_are_company_scoped(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.16' => ['view', 'create']]);

        $other = RefundReason::factory()->create(); // another company

        $response = $this->actingAs($user)->get('/masters/refund-reasons');
        $response->assertOk();
        $rows = collect($response->original->getData()['page']['props']['rows'] ?? []);
        $this->assertTrue($rows->every(fn ($r) => $r['id'] !== $other->id));
    }

    // ---------------- isInUse delete guard ----------------

    public function test_discount_type_in_use_refuses_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.9' => ['view', 'void']]);
        $type = DiscountType::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Goodwill write-down',
        ]);
        $invoice = $this->openInvoice($user);

        InvoiceDiscount::create([
            'invoice_id' => $invoice->id,
            'kind' => 'discount', 'mode' => 'percent', 'value' => 10,
            'reason' => 'Goodwill write-down', 'status' => 'pending',
        ]);

        $this->actingAs($user)->delete("/masters/discount-types/{$type->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNotNull($type->fresh());
    }

    public function test_waiver_kind_does_not_block_discount_type_and_vice_versa(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.9' => ['view', 'void'], 'A9.10' => ['view', 'void']]);
        $invoice = $this->openInvoice($user);

        // A discount row citing the name blocks the DISCOUNT type…
        $type = DiscountType::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Shared name reason',
        ]);
        InvoiceDiscount::create([
            'invoice_id' => $invoice->id,
            'kind' => 'discount', 'mode' => 'percent', 'value' => 10,
            'reason' => 'Shared name reason', 'status' => 'approved',
        ]);
        $this->actingAs($user)->delete("/masters/discount-types/{$type->id}")
            ->assertSessionHasErrors('delete');

        // …but the same NAME on a WAIVER reason stays deletable.
        $waiver = WaiverReason::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Shared name reason',
        ]);
        $this->actingAs($user)->delete("/masters/waiver-reasons/{$waiver->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('waiver_reasons', ['id' => $waiver->id]);
    }

    public function test_refund_reason_in_use_refuses_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.16' => ['view', 'void']]);
        $reason = RefundReason::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Billed in error',
        ]);
        $invoice = $this->openInvoice($user);

        Refund::create([
            'invoice_id' => $invoice->id,
            'refund_number' => 'RFD-T00001',
            'amount' => 50, 'method' => 'cash',
            'reason' => 'Billed in error', 'status' => 'posted',
        ]);

        $this->actingAs($user)->delete("/masters/refund-reasons/{$reason->id}")
            ->assertSessionHasErrors('delete');
    }

    // ---------------- consumer props ----------------

    public function test_invoice_show_sends_reason_lists_split_by_kind(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view']]);

        DiscountType::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Staff dependant', 'active' => true,
        ]);
        DiscountType::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Retired scheme', 'active' => false,
        ]);
        WaiverReason::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Social welfare', 'active' => true,
        ]);

        $invoice = $this->openInvoice($user);

        $response = $this->actingAs($user)->get("/billing/invoices/{$invoice->id}");
        $response->assertOk();
        $props = $response->original->getData()['page']['props'];

        $this->assertEquals(['Staff dependant'], $props['discountReasons']);
        $this->assertEquals(['Social welfare'], $props['waiverReasons']);
    }

    public function test_payment_show_sends_refund_reasons(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view']]);

        RefundReason::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Overpayment', 'active' => true,
        ]);
        RefundReason::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Inactive one', 'active' => false,
        ]);

        $invoice = $this->openInvoice($user);

        $response = $this->actingAs($user)->get("/payments/invoices/{$invoice->id}");
        $response->assertOk();
        $props = $response->original->getData()['page']['props'];

        $this->assertEquals(['Overpayment'], $props['refundReasons']);
    }
}
