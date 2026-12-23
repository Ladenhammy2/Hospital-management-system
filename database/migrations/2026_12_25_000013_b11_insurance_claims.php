<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B11 — insurance claims lifecycle. Extends the B9.4 shell
 *  (`draft → submitted`) into the full paper trail:
 *
 *   insurance_claims gains the lifecycle stamps (query / rejection /
 *   resubmission / cancel), an attempt counter (same paper, V-8), the
 *   covering pre-auth link and an over-limit flag (advisory, D5).
 *   insurance_claim_events is the append-only tracking feed (B11.3).
 *   insurance_preauths (`PAU-*`) hold insurer pre-authorizations
 *   anchored to the coverage link — enforced only when the sponsor
 *   arms `requires_preauth` (D4).
 *   insurance_remittances (`RMT-*`) are the sponsor settlement papers
 *   (B11.4) — finance-desk money, no cashier shift (D1, mirrors
 *   supplier_payments); `insurance_remittance_allocations` are the
 *   per-invoice legs that derive settlement (D2, F-10). */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- B11.1 — pre-authorization (created first: the
        //  claims alter constrains it) ----------
        Schema::create('insurance_preauths', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('preauth_number', 30);
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('patient_sponsor_id')->constrained('patient_sponsors')->cascadeOnDelete();
            $table->foreignId('sponsor_id')->nullable()->constrained('sponsors')->nullOnDelete();
            $table->decimal('amount_requested', 12, 2);
            $table->decimal('amount_approved', 12, 2)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->string('status', 12)->default('draft');  // draft|submitted|approved|rejected|expired|exhausted
            $table->string('insurer_ref', 60)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'preauth_number'], 'preauth_number_unique');
            $table->index(['patient_sponsor_id', 'status'], 'preauth_coverage_idx');
        });

        // ---------- claim lifecycle stamps ----------
        Schema::table('insurance_claims', function (Blueprint $table) {
            $table->foreignId('preauth_id')->nullable()->after('patient_sponsor_id')
                ->constrained('insurance_preauths')->nullOnDelete();
            $table->unsignedSmallInteger('attempt')->default(1)->after('status');
            $table->boolean('exceeds_limit')->default(false)->after('attempt');
            $table->timestamp('last_event_at')->nullable()->after('submitted_at');
            $table->foreignId('queried_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('queried_at')->nullable();
            $table->string('query_note', 500)->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->string('rejection_ref', 60)->nullable();
            $table->foreignId('resubmitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resubmitted_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
        });

        // ---------- B11.3 — the tracking feed (append-only, no deletes) ----------
        Schema::create('insurance_claim_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('insurance_claim_id')->constrained('insurance_claims')->cascadeOnDelete();
            $table->string('event', 30);          // prepared|submitted|queried|answered|rejected|resubmitted|remitted|part_paid|paid|reversed|cancelled
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['insurance_claim_id', 'created_at'], 'clmevent_claim_idx');
        });

        // ---------- B11.4 — sponsor remittances (finance desk, no till) ----------
        Schema::create('insurance_remittances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('remittance_number', 30);
            $table->foreignId('sponsor_id')->nullable()->constrained('sponsors')->nullOnDelete();
            $table->foreignId('insurance_claim_id')->nullable()
                ->constrained('insurance_claims')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('method', 20);        // cash|bank|cheque|mobile — sponsor vocab, not till money
            $table->string('reference', 60)->nullable();
            $table->string('client_ref', 64)->nullable(); // V-8 replay key per claim
            $table->string('note', 500)->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->string('status', 12)->default('posted'); // posted|reversed
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversed_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'remittance_number'], 'rmt_number_unique');
            $table->index(['insurance_claim_id'], 'rmt_claim_idx');
        });

        // ---------- B11.4 — the settlement legs (deposit_applications shape) ----------
        Schema::create('insurance_remittance_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('insurance_remittance_id')
                ->constrained('insurance_remittances')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['insurance_remittance_id'], 'rmtalloc_rmt_idx');
            $table->index(['invoice_id'], 'rmtalloc_invoice_idx');
        });

        // ---------- B11.1 arming flag on the sponsor master ----------
        Schema::table('sponsors', function (Blueprint $table) {
            $table->boolean('requires_preauth')->default(false)->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('sponsors', function (Blueprint $table) {
            $table->dropColumn('requires_preauth');
        });
        Schema::dropIfExists('insurance_remittance_allocations');
        Schema::dropIfExists('insurance_remittances');
        Schema::dropIfExists('insurance_claim_events');
        Schema::table('insurance_claims', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preauth_id');
            $table->dropConstrainedForeignId('queried_by');
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropConstrainedForeignId('resubmitted_by');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn([
                'attempt', 'exceeds_limit', 'last_event_at',
                'queried_at', 'query_note',
                'rejected_at', 'rejection_reason', 'rejection_ref',
                'resubmitted_at', 'cancelled_at', 'cancel_reason',
            ]);
        });
        Schema::dropIfExists('insurance_preauths');
    }
};
