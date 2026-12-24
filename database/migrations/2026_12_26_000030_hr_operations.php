<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B13 — Human Resources operations: roster (B13.3), leave (B13.2),
 *  attendance (B13.1) and payroll (B13.4).
 *
 *  duty_rosters / duty_roster_shifts — the plan: one roster per
 *      branch + department + month; draft → published → archived.
 *      One shift per staff per day per roster (clash guard).
 *  leave_requests / leave_balances — planned absence + entitlement
 *      ledger. taken / pending / remaining are DERIVED from requests
 *      (F-10); the balance row only holds entitlement inputs.
 *  attendance_records — the reality: one row per staff per day,
 *      late/overtime minutes computed against the rostered shift;
 *      supervisor verification locks the month for payroll.
 *  staff_salary_profiles — compensation inputs. Bank account, tax PIN
 *      and statutory numbers are TEXT columns holding ciphertext from
 *      the model's `encrypted` cast (P-2 field-level encryption).
 *  payroll_runs / payslips — PAY-* / PSLIP-* gap-aware numbers (F-9);
 *      draft → calculated → approved → paid | cancelled. Approved runs
 *      are sealed (F-1); the GL voucher links back via journal_entry_id
 *      and the run is pinned to a fiscal period (F-7). */
return new class extends Migration
{
    public function up(): void
    {
        // ---------------- B13.3 Duty Roster ----------------
        Schema::create('duty_rosters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->string('title', 150);
            $table->string('period_month', 7);                 // YYYY-MM
            $table->string('status', 20)->default('draft');    // draft | published | archived
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'branch_id', 'period_month'], 'roster_period_idx');
            $table->index(['department_id', 'status'], 'roster_dept_status_idx');
        });

        Schema::create('duty_roster_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('duty_roster_id')->constrained('duty_rosters')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignId('shift_definition_id')->constrained('shift_definitions')->restrictOnDelete();
            $table->date('shift_date');
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['duty_roster_id', 'staff_id', 'shift_date'], 'roster_shift_unique');
            $table->index(['staff_id', 'shift_date'], 'roster_shift_staff_date_idx');
        });

        // ---------------- B13.2 Leave ----------------
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->date('starts_at');
            $table->date('ends_at');
            $table->decimal('days_count', 5, 1);               // half-days allowed
            $table->string('reason', 500);
            $table->string('attachment_path', 255)->nullable(); // private disk, S-17
            $table->string('attachment_name', 255)->nullable();
            $table->string('status', 20)->default('pending');  // pending | approved | rejected | cancelled
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status'], 'leave_req_status_idx');
            $table->index(['staff_id', 'starts_at', 'ends_at'], 'leave_req_window_idx');
        });

        Schema::create('leave_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('entitled_days', 5, 1)->default(0);
            $table->decimal('carried_forward_days', 5, 1)->default(0);
            $table->decimal('manual_adjustment_days', 5, 1)->default(0); // +/-; audited with reason
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'staff_id', 'leave_type_id', 'year'], 'leave_balance_unique');
        });

        // ---------------- B13.1 Attendance ----------------
        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->date('attendance_date');
            $table->foreignId('shift_definition_id')->nullable()->constrained('shift_definitions')->nullOnDelete();
            $table->foreignId('duty_roster_shift_id')->nullable()->constrained('duty_roster_shifts')->nullOnDelete();
            $table->foreignId('leave_request_id')->nullable()->constrained('leave_requests')->nullOnDelete();
            $table->timestamp('clock_in_at')->nullable();
            $table->timestamp('clock_out_at')->nullable();
            // present | absent | late | half_day | on_leave | rest_day
            $table->string('status', 20)->default('present');
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('overtime_minutes')->default(0);
            $table->unsignedInteger('worked_minutes')->default(0);
            $table->string('verification_status', 20)->default('pending'); // pending | verified
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'staff_id', 'attendance_date'], 'attendance_staff_day_unique');
            $table->index(['branch_id', 'attendance_date'], 'attendance_branch_date_idx');
            $table->index(['verification_status'], 'attendance_verify_idx');
        });

        // ---------------- B13.4 Payroll ----------------
        Schema::create('staff_salary_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->string('salary_type', 20)->default('monthly'); // monthly | hourly | contract
            $table->decimal('base_salary', 14, 2)->default(0);
            $table->decimal('hourly_rate', 12, 2)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->text('bank_account_no')->nullable();   // ciphertext (P-2)
            $table->text('tax_pin')->nullable();           // ciphertext (P-2)
            $table->text('nssf_no')->nullable();           // ciphertext (P-2)
            $table->text('nhif_no')->nullable();           // ciphertext (P-2)
            $table->json('fixed_allowances')->nullable();  // [{code,name,amount,taxable}]
            $table->json('fixed_deductions')->nullable();  // [{code,name,amount}]
            $table->date('effective_from')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'staff_id'], 'salary_profile_staff_unique');
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('run_number', 30);
            $table->string('period_month', 7);                      // YYYY-MM
            $table->foreignId('fiscal_period_id')->nullable()->constrained('fiscal_periods')->nullOnDelete();
            // draft | calculated | approved | paid | cancelled
            $table->string('status', 20)->default('draft');
            $table->decimal('total_basic', 14, 2)->default(0);
            $table->decimal('total_allowances', 14, 2)->default(0);
            $table->decimal('total_overtime', 14, 2)->default(0);
            $table->decimal('total_gross', 14, 2)->default(0);
            $table->decimal('total_paye', 14, 2)->default(0);
            $table->decimal('total_nssf', 14, 2)->default(0);
            $table->decimal('total_nhif', 14, 2)->default(0);
            $table->decimal('total_housing_levy', 14, 2)->default(0);
            $table->decimal('total_other_deductions', 14, 2)->default(0);
            $table->decimal('total_deductions', 14, 2)->default(0);
            $table->decimal('total_net', 14, 2)->default(0);
            $table->unsignedInteger('staff_count')->default(0);
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('calculated_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('payment_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'run_number'], 'payroll_run_number_unique');
            $table->index(['company_id', 'branch_id', 'period_month'], 'payroll_period_idx');
            $table->index(['status'], 'payroll_status_idx');
        });

        Schema::create('payslips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->string('payslip_number', 30);
            $table->decimal('base_salary', 14, 2)->default(0);
            $table->json('allowances')->nullable();        // itemized snapshot (D-8)
            $table->decimal('allowances_total', 14, 2)->default(0);
            $table->decimal('overtime_hours', 8, 2)->default(0);
            $table->decimal('overtime_pay', 14, 2)->default(0);
            $table->decimal('absence_deduction', 14, 2)->default(0);
            $table->decimal('gross_pay', 14, 2)->default(0);
            $table->decimal('taxable_pay', 14, 2)->default(0);
            $table->decimal('paye', 14, 2)->default(0);
            $table->decimal('nssf', 14, 2)->default(0);
            $table->decimal('nhif', 14, 2)->default(0);
            $table->decimal('housing_levy', 14, 2)->default(0);
            $table->json('deductions')->nullable();        // itemized snapshot (D-8)
            $table->decimal('deductions_total', 14, 2)->default(0);
            $table->decimal('net_pay', 14, 2)->default(0);
            $table->decimal('days_worked', 5, 1)->default(0);
            $table->decimal('days_absent', 5, 1)->default(0);
            $table->decimal('days_leave', 5, 1)->default(0);
            $table->string('status', 20)->default('draft'); // draft | approved | paid | cancelled
            $table->unsignedSmallInteger('printed_count')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'payslip_number'], 'payslip_number_unique');
            $table->unique(['payroll_run_id', 'staff_id'], 'payslip_run_staff_unique');
            $table->index(['staff_id', 'status'], 'payslip_staff_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payslips');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('staff_salary_profiles');
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('leave_balances');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('duty_roster_shifts');
        Schema::dropIfExists('duty_rosters');
    }
};
