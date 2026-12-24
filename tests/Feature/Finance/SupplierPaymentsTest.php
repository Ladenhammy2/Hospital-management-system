<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B12.3 — Accounts Payable disbursements and supplier payments register. */
class SupplierPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        TenantContext::set($company->id, $branch->id);

        return $user;
    }

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B12.3'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function matchedInvoice(User $user, float $total = 10000.00): SupplierInvoice
    {
        $supplier = Supplier::create([
            'company_id' => $user->company_id,
            'code' => 'SUP-TEST-001',
            'name' => 'Pharma Wholesaler Ltd',
            'active' => true,
        ]);

        return SupplierInvoice::create([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'supplier_id' => $supplier->id,
            'sinv_number' => 'SINV-TEST-001',
            'invoice_no' => 'INV-PW-9988',
            'invoice_date' => now()->subDays(5)->toDateString(),
            'total' => $total,
            'paid_total' => 0.00,
            'status' => 'matched',
            'created_by' => $user->id,
        ]);
    }

    public function test_guest_is_redirected(): void
    {
        $this->get('/finance/supplier-payments')->assertRedirect('/login');
    }

    public function test_denied_without_caps(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/finance/supplier-payments')->assertForbidden();
        $this->actingAs($user)->post('/finance/supplier-payments', [])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied',
            'page_key' => 'B12.3',
        ]);
    }

    public function test_store_disburses_payment_and_posts_gl(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $invoice = $this->matchedInvoice($user, 12000.00);

        $response = $this->actingAs($user)->post('/finance/supplier-payments', [
            'supplier_invoice_id' => $invoice->id,
            'amount' => 5000.00,
            'method' => 'cash',
        ]);

        $payment = SupplierPayment::sole();
        $this->assertSame($invoice->id, $payment->supplier_invoice_id);
        $this->assertEquals(5000.00, (float) $payment->amount);
        $this->assertSame('posted', $payment->status);

        // Invoice paid_total rolls up
        $invoice->refresh();
        $this->assertEquals(5000.00, (float) $invoice->paid_total);
        $this->assertSame('matched', $invoice->status); // partially paid remains matched until fully paid

        // Verify GL journal entry was auto-posted
        $journal = JournalEntry::where('source_type', SupplierPayment::class)
            ->where('source_id', $payment->id)
            ->first();
        $this->assertNotNull($journal);
        $this->assertSame('posted', $journal->status);
        $this->assertEquals(5000.00, $journal->totalDebit());
        $this->assertEquals(5000.00, $journal->totalCredit());

        $response->assertRedirect(route('finance.supplier-payments.index'));
    }

    public function test_reverse_supplier_payment_unwinds_invoice_and_reverses_gl(): void
    {
        $payer = $this->makeUser();
        $this->grant($payer, ['view', 'create', 'void']);

        $invoice = $this->matchedInvoice($payer, 8000.00);

        $this->actingAs($payer)->post('/finance/supplier-payments', [
            'supplier_invoice_id' => $invoice->id,
            'amount' => 8000.00,
            'method' => 'cash',
        ]);

        $payment = SupplierPayment::sole();
        $this->assertEquals('paid', $invoice->fresh()->status);

        // Payer attempts self-reversal -> denied (Z-4)
        $this->actingAs($payer)->post("/finance/supplier-payments/{$payment->id}/reverse", [
            'reason' => 'Self reversal attempt',
        ])->assertSessionHasErrors(['payment']);

        // Second user reverses
        $reviewer = User::factory()->create([
            'company_id' => $payer->company_id,
            'branch_id' => $payer->branch_id,
            'status' => 'active',
        ]);
        $this->grant($reviewer, ['view', 'void']);

        $this->actingAs($reviewer)->post("/finance/supplier-payments/{$payment->id}/reverse", [
            'reason' => 'Cheque cancelled by bank',
        ])->assertRedirect();

        $payment->refresh();
        $this->assertSame('reversed', $payment->status);

        // Invoice balance re-opened
        $invoice->refresh();
        $this->assertEquals(0.00, (float) $invoice->paid_total);
        $this->assertSame('matched', $invoice->status);

        // Journal entry reversed
        $originalJe = JournalEntry::where('source_type', SupplierPayment::class)
            ->where('source_id', $payment->id)
            ->whereNull('reverses_id')
            ->first();
        $this->assertNotNull($originalJe->reversed_by_id);
    }
}
