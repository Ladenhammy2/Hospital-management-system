<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.8 — department indents: the internal pull. A department asks a
 *  store for stock; the store approves (Z-4, B10.8S override) and
 *  issues — each issue posts FEFO `issue` movements through the locked
 *  ledger, so department consumption reconciles against stock 1:1.
 *
 *    draft → submitted → approved → issued | part_issued → closed
 *      │                    ↘ rejected      └─ partial issues keep
 *      └→ cancelled            terminal        the indent open until
 *        (draft/submitted)                     fulfilled or closed
 *
 *  Access split: dept members (department_user) raise/cancel; store
 *  members (store_user) approve/reject/issue — strict I-9 both ends. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('department_indents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('indent_number', 30);
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->date('needed_by')->nullable();
            $table->string('status', 14)->default('draft');
            $table->string('note', 500)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('reject_reason', 300)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'indent_number'], 'ind_number_unique');
            $table->index(['store_id', 'status'], 'ind_store_idx');
            $table->index(['department_id', 'status'], 'ind_dept_idx');
        });

        Schema::create('department_indent_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_indent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained()->restrictOnDelete();
            $table->decimal('qty_requested', 14, 3);
            $table->decimal('qty_issued', 14, 3)->default(0);
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->index('drug_id', 'dii_drug_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('department_indent_items');
        Schema::dropIfExists('department_indents');
    }
};
