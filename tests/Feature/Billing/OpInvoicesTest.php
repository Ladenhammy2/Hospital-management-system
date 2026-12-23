<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B9.1 — the consolidated OP invoice: every live bill for a patient
 *  folded into one document, grouped by charge source (visit → lab →
 *  imaging → prescription → dispensation → manual). Lines keep their
 *  source invoice number + status; cancelled bills never appear. */
class OpInvoicesTest extends TestCase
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

    protected function patient(User $user): Patient
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    protected function bill(Patient $patient, string $source, float $total,
        string $status = 'unpaid', array $lines = []): Invoice
    {
        TenantContext::set($patient->company_id, $patient->branch_id);
        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-OP'.fake()->unique()->numberBetween(1000, 99999),
            'status' => $status, 'total' => $total,
            'paid_total' => $status === 'paid' ? $total : 0,
            'source_type' => $source,
        ]);
        $lines = $lines ?: [['description' => 'Charge', 'quantity' => 1,
            'unit_price' => $total, 'total' => $total]];
        foreach ($lines as $l) {
            InvoiceItem::create(['invoice_id' => $invoice->id] + $l);
        }

        return $invoice;
    }

    public function test_landing_lists_patients_with_live_bills_rolled_up(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view']]);
        $patient = $this->patient($user);
        $this->bill($patient, 'lab_order', 500, 'paid');
        $this->bill($patient, 'imaging_order', 300, 'unpaid');
        $this->bill($patient, 'manual', 100, 'cancelled'); // voided — invisible

        $this->actingAs($user)->get('/billing/op-invoice')
            ->assertInertia(fn ($page) => $page
                ->component('Billing/OpInvoices')
                ->has('patients', 1)
                ->where('patients.0.patient_id', $patient->id)
                ->where('patients.0.invoices', 2)
                ->where('patients.0.billed', 800)
                ->where('patients.0.due', 300)
                ->where('patients.0.status', 'part_paid'));
    }

    public function test_consolidated_invoice_groups_lines_with_totals_and_status(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view']]);
        $patient = $this->patient($user);

        $this->bill($patient, 'visit', 1500, 'paid',
            [['description' => 'Consultation Fees — Dr X', 'quantity' => 1,
                'unit_price' => 1500, 'total' => 1500, 'source_type' => 'manual']]);
        $this->bill($patient, 'lab_order', 700, 'unpaid');
        $imaging = $this->bill($patient, 'imaging_order', 1200, 'part_paid');
        $imaging->forceFill(['paid_total' => 200])->save();
        $this->bill($patient, 'prescription', 350, 'unpaid');

        $this->actingAs($user)->get("/billing/op-invoice/{$patient->id}")
            ->assertInertia(fn ($page) => $page
                ->component('Billing/OpInvoice')
                ->where('patient.mrn', $patient->mrn)
                // Category order — consult → lab → radiology → Rx.
                ->where('sections.0.key', 'visit')
                ->where('sections.1.key', 'lab_order')
                ->where('sections.2.key', 'imaging_order')
                ->where('sections.3.key', 'prescription')
                ->where('sections.0.billed', 1500)
                ->where('sections.2.billed', 1200)
                ->where('sections.2.paid', 200)
                ->where('sections.0.lines.0.description', 'Consultation Fees — Dr X')
                ->where('sections.0.lines.0.status', 'paid')
                ->where('totals.billed', 3750)
                ->where('totals.paid', 1700)
                ->where('totals.due', 2050)
                ->where('totals.invoices', 4));
    }

    public function test_cancelled_bill_lines_never_appear(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view']]);
        $patient = $this->patient($user);
        $this->bill($patient, 'lab_order', 500, 'cancelled');
        $this->bill($patient, 'manual', 100, 'unpaid');

        $this->actingAs($user)->get("/billing/op-invoice/{$patient->id}")
            ->assertInertia(fn ($page) => $page
                ->has('sections', 1)
                ->where('sections.0.key', 'manual')
                ->where('totals.billed', 100));
    }

    public function test_routes_deny_without_b91(): void
    {
        $user = $this->makeUser();
        $this->grant($user, []);
        $patient = $this->patient($user);

        $this->actingAs($user)->get('/billing/op-invoice')->assertForbidden();
        $this->actingAs($user)->get("/billing/op-invoice/{$patient->id}")->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B9.1']);
    }
}
