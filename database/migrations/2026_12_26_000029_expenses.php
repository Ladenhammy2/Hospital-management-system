<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B12.4 — Operational expense entry and payment vouchers.
 *
 *  expenses — petty cash, vendor overheads, utilities, and operating expenses.
 *             Auto-posts a balanced journal voucher (DR Expense / CR Cash|Bank|AP).
 *             Voiding reverses the journal voucher with mandatory reason (F-1).
 *             Voucher prints track duplicates (F-9 COPY count).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('expense_number', 30);
            $table->date('expense_date');
            $table->foreignId('expense_category_id')->constrained('expense_categories');
            $table->string('payee', 150);
            $table->string('description', 255);
            $table->decimal('amount', 14, 2);
            $table->string('method', 20)->default('cash'); // cash | bank | cheque | mobile | on_credit
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('reference', 100)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('status', 20)->default('posted'); // posted | voided
            $table->string('voided_reason', 300)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedSmallInteger('printed_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'expense_number']);
            $table->index(['company_id', 'expense_date']);
            $table->index(['company_id', 'status']);
            $table->index(['expense_category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
