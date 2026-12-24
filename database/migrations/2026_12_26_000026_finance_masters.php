<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A9.12, A9.13, A9.14, A9.15 — Finance & General Ledger Masters.
 *
 *  gl_accounts        — Chart of accounts: assets, liabilities, equity,
 *                       revenue, expenses. Seeded system accounts cannot
 *                       have their codes changed or be deleted.
 *  fiscal_periods     — Fiscal years & periods: start/end dates, open/closed
 *                       status. Locked periods refuse posting (F-7).
 *  expense_categories — Operational expense classification mapping to an
 *                       expense GL account (feeds B12.4).
 *  bank_accounts      — Company bank accounts mapping to cash/bank asset
 *                       GL accounts (feeds B12.3 supplier pay & B12.4 expense).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gl_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('type', 20); // asset | liability | equity | revenue | expense
            $table->foreignId('parent_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
            $table->boolean('is_system')->default(false);
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'type']);
        });

        Schema::create('gl_account_branch', function (Blueprint $table) {
            $table->foreignId('gl_account_id')->constrained('gl_accounts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['gl_account_id', 'branch_id']);
        });

        Schema::create('fiscal_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->date('starts_at');
            $table->date('ends_at');
            $table->string('status', 20)->default('open'); // open | closed
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'starts_at', 'ends_at']);
        });

        Schema::create('fiscal_period_branch', function (Blueprint $table) {
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['fiscal_period_id', 'branch_id']);
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->foreignId('gl_account_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('expense_category_branch', function (Blueprint $table) {
            $table->foreignId('expense_category_id')->constrained('expense_categories')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['expense_category_id', 'branch_id']);
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('bank_name');
            $table->string('account_number');
            $table->string('branch_name')->nullable();
            $table->string('currency', 3)->default('KES');
            $table->foreignId('gl_account_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'account_number']);
        });

        Schema::create('bank_account_branch', function (Blueprint $table) {
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['bank_account_id', 'branch_id']);
        });

        // Seed starter Chart of Accounts (COA) for HQ company
        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        if ($companyId) {
            $accounts = [
                // [code, name, type, is_system, order]
                ['1000', 'Assets', 'asset', false, 10],
                ['1100', 'Cash on Hand', 'asset', true, 20],
                ['1110', 'Bank - Operating Account', 'asset', true, 30],
                ['1120', 'Accounts Receivable - Patients', 'asset', true, 40],
                ['1130', 'Accounts Receivable - Insurers & Sponsors', 'asset', true, 50],
                ['1140', 'Pharmacy & Medical Inventory', 'asset', true, 60],
                ['1200', 'Property, Plant & Equipment', 'asset', false, 70],

                ['2000', 'Liabilities', 'liability', false, 100],
                ['2100', 'Accounts Payable - Suppliers', 'liability', true, 110],
                ['2200', 'Patient Deposits Held', 'liability', true, 120],
                ['2300', 'Tax & VAT Payable', 'liability', true, 130],
                ['2400', 'Accrued Expenses', 'liability', false, 140],

                ['3000', 'Equity', 'equity', false, 200],
                ['3100', 'Retained Earnings', 'equity', true, 210],
                ['3200', 'Owner / Share Capital', 'equity', false, 220],

                ['4000', 'Revenue', 'revenue', false, 300],
                ['4100', 'Consultation & Outpatient Revenue', 'revenue', true, 310],
                ['4200', 'Pharmacy & Drug Sales Revenue', 'revenue', true, 320],
                ['4300', 'Laboratory Revenue', 'revenue', true, 330],
                ['4400', 'Radiology & Imaging Revenue', 'revenue', true, 340],
                ['4500', 'Procedure & Surgical Revenue', 'revenue', true, 350],
                ['4600', 'Inpatient & Nursing Revenue', 'revenue', true, 360],
                ['4900', 'Other Operating Income', 'revenue', true, 390],

                ['5000', 'Expenses', 'expense', false, 400],
                ['5100', 'Cost of Goods Sold - Pharmaceuticals', 'expense', true, 410],
                ['5200', 'Stock Expiry & Write-offs', 'expense', true, 420],
                ['5300', 'Medical & Surgical Supplies', 'expense', false, 430],
                ['5400', 'Staff Salaries & Benefits', 'expense', false, 440],
                ['5500', 'Utilities & Facility Expenses', 'expense', false, 450],
                ['5600', 'Maintenance & Repairs', 'expense', false, 460],
                ['5900', 'General & Administrative Expenses', 'expense', true, 490],
            ];

            foreach ($accounts as [$code, $name, $type, $isSystem, $order]) {
                DB::table('gl_accounts')->insertOrIgnore([
                    'company_id' => $companyId,
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'is_system' => $isSystem,
                    'display_order' => $order,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Seed default fiscal period for current year
            $year = now()->year;
            DB::table('fiscal_periods')->insertOrIgnore([
                'company_id' => $companyId,
                'code' => "FY{$year}",
                'name' => "Fiscal Year {$year}",
                'starts_at' => "{$year}-01-01",
                'ends_at' => "{$year}-12-31",
                'status' => 'open',
                'display_order' => 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Seed default bank account linked to 1110
            $bankGlId = DB::table('gl_accounts')
                ->where('company_id', $companyId)
                ->where('code', '1110')
                ->value('id');

            if ($bankGlId) {
                DB::table('bank_accounts')->insertOrIgnore([
                    'company_id' => $companyId,
                    'code' => 'BANK-001',
                    'name' => 'Main Operating Account',
                    'bank_name' => 'KCB Bank',
                    'account_number' => '1234567890',
                    'branch_name' => 'Main Branch',
                    'currency' => 'KES',
                    'gl_account_id' => $bankGlId,
                    'display_order' => 1,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Seed default expense categories linked to 5300, 5400, 5500, 5600, 5900
            $catMap = [
                ['SUP', 'Medical Supplies', '5300'],
                ['SAL', 'Salaries & Staff Welfare', '5400'],
                ['UTL', 'Utilities & Electricity', '5500'],
                ['REP', 'Repairs & Maintenance', '5600'],
                ['ADM', 'Administrative & Office', '5900'],
            ];

            foreach ($catMap as $idx => [$catCode, $catName, $glCode]) {
                $glId = DB::table('gl_accounts')
                    ->where('company_id', $companyId)
                    ->where('code', $glCode)
                    ->value('id');

                DB::table('expense_categories')->insertOrIgnore([
                    'company_id' => $companyId,
                    'code' => $catCode,
                    'name' => $catName,
                    'gl_account_id' => $glId,
                    'display_order' => $idx + 1,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_account_branch');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('expense_category_branch');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('fiscal_period_branch');
        Schema::dropIfExists('fiscal_periods');
        Schema::dropIfExists('gl_account_branch');
        Schema::dropIfExists('gl_accounts');
    }
};
