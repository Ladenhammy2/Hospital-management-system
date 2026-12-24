<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\GlService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B12.5 — Financial Statements: Trial Balance, Income Statement, Balance Sheet,
 *  and Account Ledger drilldown. */
class StatementsTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B12.5'): Role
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
        $this->get('/finance/statements')->assertRedirect('/login');
    }

    public function test_denied_without_caps(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/finance/statements')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied',
            'page_key' => 'B12.5',
        ]);
    }

    public function test_trial_balance_statement(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');

        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Consultations',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 5000, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 5000],
            ],
        ], $user);

        $this->actingAs($user)->get('/finance/statements?tab=trial_balance')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finance/Statements/Index')
                ->where('tab', 'trial_balance')
                ->where('data.totals.is_balanced', true)
                ->where('data.totals.period_debit', fn ($v) => (float) $v === 5000.0)
                ->where('data.totals.period_credit', fn ($v) => (float) $v === 5000.0)
            );
    }

    public function test_profit_and_loss_statement(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_pharmacy');
        $exp = $service->resolveAccount($user->company_id, 'expense_general');

        // Revenue: 8000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Drug sales',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 8000, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 8000],
            ],
        ], $user);

        // Expense: 3000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Office cleaning and tea',
            'lines' => [
                ['gl_account_id' => $exp->id, 'debit' => 3000, 'credit' => 0],
                ['gl_account_id' => $cash->id, 'debit' => 0, 'credit' => 3000],
            ],
        ], $user);

        $this->actingAs($user)->get('/finance/statements?tab=profit_loss')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finance/Statements/Index')
                ->where('tab', 'profit_loss')
                ->where('data.total_revenue', fn ($v) => (float) $v === 8000.0)
                ->where('data.total_expense', fn ($v) => (float) $v === 3000.0)
                ->where('data.net_income', fn ($v) => (float) $v === 5000.0)
            );
    }

    public function test_balance_sheet_equation(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');
        $ap = $service->resolveAccount($user->company_id, 'ap_suppliers');
        $inv = $service->resolveAccount($user->company_id, 'inventory');

        // Revenue transaction: DR Cash 6000 / CR Revenue 6000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Revenue',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 6000, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 6000],
            ],
        ], $user);

        // Inventory on credit: DR Inventory 4000 / CR AP 4000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Inventory receipt on credit',
            'lines' => [
                ['gl_account_id' => $inv->id, 'debit' => 4000, 'credit' => 0],
                ['gl_account_id' => $ap->id, 'debit' => 0, 'credit' => 4000],
            ],
        ], $user);

        // Assets = Cash (6000) + Inventory (4000) = 10000
        // Liabilities = AP (4000)
        // Equity = Net Income (6000)
        // Liabilities + Equity = 4000 + 6000 = 10000! Perfectly balanced!
        $this->actingAs($user)->get('/finance/statements?tab=balance_sheet')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finance/Statements/Index')
                ->where('tab', 'balance_sheet')
                ->where('data.total_assets', fn ($v) => (float) $v === 10000.0)
                ->where('data.total_liabilities', fn ($v) => (float) $v === 4000.0)
                ->where('data.total_equity', fn ($v) => (float) $v === 6000.0)
                ->where('data.total_liabilities_and_equity', fn ($v) => (float) $v === 10000.0)
                ->where('data.is_balanced', true)
            );
    }

    public function test_statement_of_cash_flows(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');
        $exp = $service->resolveAccount($user->company_id, 'expense_general');

        // Operating collection: Inflow 4000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Patient cash receipts',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 4000, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 4000],
            ],
        ], $user);

        // Operating expense: Outflow 1500
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Utility disbursement',
            'lines' => [
                ['gl_account_id' => $exp->id, 'debit' => 1500, 'credit' => 0],
                ['gl_account_id' => $cash->id, 'debit' => 0, 'credit' => 1500],
            ],
        ], $user);

        $this->actingAs($user)->get('/finance/statements?tab=cash_flow')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finance/Statements/Index')
                ->where('tab', 'cash_flow')
                ->where('data.operating.total_inflows', fn ($v) => (float) $v === 4000.0)
                ->where('data.operating.total_outflows', fn ($v) => (float) $v === 1500.0)
                ->where('data.operating.net', fn ($v) => (float) $v === 2500.0)
                ->where('data.net_change', fn ($v) => (float) $v === 2500.0)
            );
    }

    public function test_cost_center_performance_report(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $costCenter = \App\Models\CostCenter::create([
            'company_id' => $user->company_id,
            'code' => 'OPD-01',
            'name' => 'OPD Outpatient Clinic',
            'active' => true,
        ]);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');
        $exp = $service->resolveAccount($user->company_id, 'expense_general');

        // Revenue attributed to cost center: 7000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'OPD consultations',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 7000, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 7000, 'cost_center_id' => $costCenter->id],
            ],
        ], $user);

        // Expense attributed to cost center: 2000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'OPD supplies',
            'lines' => [
                ['gl_account_id' => $exp->id, 'debit' => 2000, 'credit' => 0, 'cost_center_id' => $costCenter->id],
                ['gl_account_id' => $cash->id, 'debit' => 0, 'credit' => 2000],
            ],
        ], $user);

        $this->actingAs($user)->get('/finance/statements?tab=cost_center')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finance/Statements/Index')
                ->where('tab', 'cost_center')
                ->where('data.totals.revenue', fn ($v) => (float) $v === 7000.0)
                ->where('data.totals.expense', fn ($v) => (float) $v === 2000.0)
                ->where('data.totals.net_operating_income', fn ($v) => (float) $v === 5000.0)
            );
    }

    public function test_csv_export_streams(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'export']);

        $this->actingAs($user)->get('/finance/statements-export?tab=trial_balance')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->actingAs($user)->get('/finance/statements-export?tab=cash_flow')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->actingAs($user)->get('/finance/statements-export?tab=cost_center')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }
}
