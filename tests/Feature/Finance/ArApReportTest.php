<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B12.2 — Accounts Receivable and Accounts Payable aging report tests (F-10). */
class ArApReportTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B12.2'): Role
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

    public function test_guest_is_redirected(): void
    {
        $this->get('/finance/ar-ap')->assertRedirect('/login');
    }

    public function test_denied_without_caps(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/finance/ar-ap')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied',
            'page_key' => 'B12.2',
        ]);
    }

    public function test_aging_report_calculates_ar_and_ap_brackets(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        // Patient invoice 1: 10 days old (current) -> 3000 due
        Invoice::create([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-TEST-01',
            'invoice_date' => now()->subDays(10)->toDateString(),
            'total' => 3000.00,
            'paid_total' => 0.00,
            'status' => 'unpaid',
            'created_at' => now()->subDays(10),
        ]);

        // Patient invoice 2: 45 days old (31-60 bracket) -> 2000 due
        Invoice::create([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-TEST-02',
            'invoice_date' => now()->subDays(45)->toDateString(),
            'total' => 2000.00,
            'paid_total' => 0.00,
            'status' => 'unpaid',
            'created_at' => now()->subDays(45),
        ]);

        // Supplier invoice: 15 days old (current) -> 4000 due
        $supplier = Supplier::create([
            'company_id' => $user->company_id,
            'code' => 'SUP-TEST-002',
            'name' => 'General Medical Supplies',
            'active' => true,
        ]);
        SupplierInvoice::create([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'supplier_id' => $supplier->id,
            'sinv_number' => 'SINV-TEST-01',
            'invoice_no' => 'GMS-111',
            'invoice_date' => now()->subDays(15)->toDateString(),
            'total' => 4000.00,
            'paid_total' => 0.00,
            'status' => 'matched',
            'created_at' => now()->subDays(15),
        ]);

        $response = $this->actingAs($user)->get('/finance/ar-ap');
        $response->assertOk();

        // Verify report data in Inertia response
        $response->assertInertia(fn ($page) => $page
            ->component('Finance/ArAp/Index')
            ->where('report.summary.patient_ar', fn ($v) => (float) $v === 5000.0)
            ->where('report.summary.total_ap', fn ($v) => (float) $v === 4000.0)
            ->where('report.summary.net_working_capital', fn ($v) => (float) $v === 1000.0)
            ->where('report.patient_ar.buckets.current', fn ($v) => (float) $v === 3000.0)
            ->where('report.patient_ar.buckets.31_60', fn ($v) => (float) $v === 2000.0)
            ->where('report.supplier_ap.buckets.current', fn ($v) => (float) $v === 4000.0)
        );
    }

    public function test_csv_export_streams(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'export']);

        $this->actingAs($user)->get('/finance/ar-ap-export?type=all')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }
}
