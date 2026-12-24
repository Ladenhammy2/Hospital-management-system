<?php

namespace Tests\Feature\Finance;

use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\GlService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B12.4 — Operating and overhead expenses: GL auto-posting,
 *  voucher printing (F-9), and Z-4 reversal on void. */
class ExpensesTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B12.4'): Role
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
        $this->get('/finance/expenses')->assertRedirect('/login');
    }

    public function test_denied_without_caps(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/finance/expenses')->assertForbidden();
        $this->actingAs($user)->get('/finance/expenses/new')->assertForbidden();
        $this->actingAs($user)->post('/finance/expenses', [])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied',
            'page_key' => 'B12.4',
        ]);
    }

    public function test_record_expense_creates_voucher_and_gl_journal(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $service = app(GlService::class);
        $expGl = $service->resolveAccount($user->company_id, 'expense_general');

        $category = ExpenseCategory::create([
            'company_id' => $user->company_id,
            'code' => 'TEST-CAT',
            'name' => 'Test Category',
            'gl_account_id' => $expGl->id,
            'active' => true,
        ]);

        $response = $this->actingAs($user)->post('/finance/expenses', [
            'expense_date' => now()->toDateString(),
            'expense_category_id' => $category->id,
            'payee' => 'Kenya Power Ltd',
            'description' => 'Clinic electricity bill',
            'amount' => 4500.00,
            'method' => 'cash',
        ]);

        $expense = Expense::sole();
        $this->assertSame('posted', $expense->status);
        $this->assertSame('Kenya Power Ltd', $expense->payee);
        $this->assertEquals(4500.00, (float) $expense->amount);
        $this->assertNotNull($expense->journal_entry_id);

        $journal = JournalEntry::find($expense->journal_entry_id);
        $this->assertNotNull($journal);
        $this->assertSame('posted', $journal->status);
        $this->assertEquals(4500.00, $journal->totalDebit());
        $this->assertEquals(4500.00, $journal->totalCredit());

        $response->assertRedirect(route('finance.expenses.show', $expense));
    }

    public function test_bank_method_requires_bank_account(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $category = ExpenseCategory::create([
            'company_id' => $user->company_id,
            'code' => 'OFFICE',
            'name' => 'Office Supplies',
            'active' => true,
        ]);

        $this->actingAs($user)->post('/finance/expenses', [
            'expense_date' => now()->toDateString(),
            'expense_category_id' => $category->id,
            'payee' => 'Stationery Shop',
            'description' => 'Printing paper and ink',
            'amount' => 1200.00,
            'method' => 'bank',
            'bank_account_id' => null, // missing bank account
        ])->assertSessionHasErrors(['bank_account_id']);

        $this->assertSame(0, Expense::count());
    }

    public function test_print_increments_count_and_tracks_duplicate(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $category = ExpenseCategory::create([
            'company_id' => $user->company_id,
            'code' => 'PETTY',
            'name' => 'Petty Cash',
            'active' => true,
        ]);

        $this->actingAs($user)->post('/finance/expenses', [
            'expense_date' => now()->toDateString(),
            'expense_category_id' => $category->id,
            'payee' => 'Driver',
            'description' => 'Fuel for ambulance',
            'amount' => 2000.00,
            'method' => 'cash',
        ]);

        $expense = Expense::sole();
        $this->assertSame(0, $expense->printed_count);

        // First print -> printed_count = 1, is_copy = false
        $this->actingAs($user)->get("/finance/expenses/{$expense->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('expense.printed_count', 1)->where('expense.is_copy', false));

        $this->assertSame(1, $expense->fresh()->printed_count);

        // Second print -> printed_count = 2, is_copy = true (F-9)
        $this->actingAs($user)->get("/finance/expenses/{$expense->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('expense.printed_count', 2)->where('expense.is_copy', true));

        $this->assertSame(2, $expense->fresh()->printed_count);
    }

    public function test_void_expense_reverses_gl_and_enforces_z4(): void
    {
        $creator = $this->makeUser();
        $this->grant($creator, ['view', 'create', 'void']);

        $category = ExpenseCategory::create([
            'company_id' => $creator->company_id,
            'code' => 'MAINT',
            'name' => 'Repairs & Maintenance',
            'active' => true,
        ]);

        $this->actingAs($creator)->post('/finance/expenses', [
            'expense_date' => now()->toDateString(),
            'expense_category_id' => $category->id,
            'payee' => 'Plumber',
            'description' => 'Fix pipe leak',
            'amount' => 1500.00,
            'method' => 'cash',
        ]);

        $expense = Expense::sole();

        // Creator attempts to self-void without approve override -> denied (Z-4)
        $this->actingAs($creator)->post("/finance/expenses/{$expense->id}/void", [
            'reason' => 'Self void attempt',
        ])->assertSessionHasErrors(['reason']);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied',
            'page_key' => 'B12.4',
        ]);

        // Second user voids -> succeeds and reverses GL entry
        $supervisor = User::factory()->create([
            'company_id' => $creator->company_id,
            'branch_id' => $creator->branch_id,
            'status' => 'active',
        ]);
        $this->grant($supervisor, ['view', 'void']);

        $this->actingAs($supervisor)->post("/finance/expenses/{$expense->id}/void", [
            'reason' => 'Wrong department expense recorded',
        ])->assertRedirect();

        $expense->refresh();
        $this->assertSame('voided', $expense->status);
        $this->assertSame('Wrong department expense recorded', $expense->voided_reason);

        // Verify linked journal entry was reversed
        $originalJe = JournalEntry::find($expense->journal_entry_id);
        $this->assertNotNull($originalJe->reversed_by_id);

        $reversalJe = JournalEntry::find($originalJe->reversed_by_id);
        $this->assertNotNull($reversalJe);
        $this->assertSame('posted', $reversalJe->status);
    }
}
