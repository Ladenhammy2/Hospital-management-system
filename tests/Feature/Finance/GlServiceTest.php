<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalPeriod;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\GlService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B12.1 — GlService engine tests: balance invariant, period lock,
 *  reversal immutability, and ledger/TB calculation. */
class GlServiceTest extends TestCase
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

    public function test_post_creates_balanced_entry_and_lines(): void
    {
        $user = $this->makeUser();
        $service = app(GlService::class);

        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');

        $entry = $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Consultation collection',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 1500.00, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 1500.00],
            ],
        ], $user);

        $this->assertNotNull($entry->id);
        $this->assertStringStartsWith('JE-', $entry->entry_number);
        $this->assertSame('posted', $entry->status);
        $this->assertSame(2, $entry->lines()->count());
        $this->assertEquals(1500.00, $entry->totalDebit());
        $this->assertEquals(1500.00, $entry->totalCredit());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create',
            'page_key' => 'B12.1',
            'record_type' => JournalEntry::class,
        ]);
    }

    public function test_post_fails_when_unbalanced(): void
    {
        $user = $this->makeUser();
        $service = app(GlService::class);

        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');

        $this->expectException(ValidationException::class);

        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Unbalanced entry',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 1000.00, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 900.00],
            ],
        ], $user);
    }

    public function test_post_fails_when_fewer_than_two_lines(): void
    {
        $user = $this->makeUser();
        $service = app(GlService::class);

        $cash = $service->resolveAccount($user->company_id, 'cash');

        $this->expectException(ValidationException::class);

        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Single line entry',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 500.00, 'credit' => 0],
            ],
        ], $user);
    }

    public function test_post_refused_when_fiscal_period_is_closed(): void
    {
        $user = $this->makeUser();
        $service = app(GlService::class);

        // Close the period for today
        $today = now()->toDateString();
        $period = FiscalPeriod::where('company_id', $user->company_id)
            ->where('starts_at', '<=', $today)
            ->where('ends_at', '>=', $today)
            ->first();

        if (! $period) {
            $period = FiscalPeriod::create([
                'company_id' => $user->company_id,
                'code' => 'FY-LOCK',
                'name' => 'Locked Period',
                'starts_at' => now()->startOfYear()->toDateString(),
                'ends_at' => now()->endOfYear()->toDateString(),
                'status' => 'closed',
            ]);
        } else {
            $period->forceFill(['status' => 'closed'])->save();
        }

        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');

        $this->expectException(ValidationException::class);

        $service->post([
            'entry_date' => $today,
            'memo' => 'Closed period entry',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 200.00, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 200.00],
            ],
        ], $user);
    }

    public function test_reverse_mirrors_debits_and_credits(): void
    {
        $user = $this->makeUser();
        $service = app(GlService::class);

        $cash = $service->resolveAccount($user->company_id, 'cash');
        $ar = $service->resolveAccount($user->company_id, 'ar_patients');

        $entry = $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Original entry',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 800.00, 'credit' => 0, 'memo' => 'Debit leg'],
                ['gl_account_id' => $ar->id, 'debit' => 0, 'credit' => 800.00, 'memo' => 'Credit leg'],
            ],
        ], $user);

        $reversal = $service->reverse($entry, 'Correction of error', $user);

        $this->assertNotNull($reversal->id);
        $this->assertSame($entry->id, $reversal->reverses_id);
        $this->assertSame($reversal->id, $entry->fresh()->reversed_by_id);

        // Verify debits and credits were swapped
        $revCash = $reversal->lines()->where('gl_account_id', $cash->id)->sole();
        $this->assertEquals(0.00, (float) $revCash->debit);
        $this->assertEquals(800.00, (float) $revCash->credit);

        $revAr = $reversal->lines()->where('gl_account_id', $ar->id)->sole();
        $this->assertEquals(800.00, (float) $revAr->debit);
        $this->assertEquals(0.00, (float) $revAr->credit);

        // Second reversal must be rejected
        $this->expectException(ValidationException::class);
        $service->reverse($entry, 'Double reversal attempt', $user);
    }

    public function test_trial_balance_and_account_ledger(): void
    {
        $user = $this->makeUser();
        $service = app(GlService::class);

        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');
        $exp = $service->resolveAccount($user->company_id, 'stock_writeoff');
        $inv = $service->resolveAccount($user->company_id, 'inventory');

        // Entry 1: DR Cash 1000 / CR Rev 1000
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Revenue received',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 1000.00, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 1000.00],
            ],
        ], $user);

        // Entry 2: DR Expense 300 / CR Inv 300
        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Stock writeoff',
            'lines' => [
                ['gl_account_id' => $exp->id, 'debit' => 300.00, 'credit' => 0],
                ['gl_account_id' => $inv->id, 'debit' => 0, 'credit' => 300.00],
            ],
        ], $user);

        // Check Trial Balance
        $tb = $service->trialBalance($user->company_id);
        $this->assertTrue($tb['totals']['is_balanced']);
        $this->assertEquals(1300.00, $tb['totals']['period_debit']);
        $this->assertEquals(1300.00, $tb['totals']['period_credit']);

        // Check Account Ledger for Cash
        $ledger = $service->accountLedger($cash);
        $this->assertEquals(1000.00, $ledger['period_debit']);
        $this->assertEquals(0.00, $ledger['period_credit']);
        $this->assertEquals(1000.00, $ledger['closing_balance']);
        $this->assertCount(1, $ledger['lines']);
    }
}
