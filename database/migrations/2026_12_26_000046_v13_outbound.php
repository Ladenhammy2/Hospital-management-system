<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** V-13 outbound pushes — the two new integration surfaces:
 *
 *  payment_requests — a cashier-initiated outbound payment request
 *      (mobile-money/link) waiting on the provider's callback. The
 *      provider's reply lands on `POST /api/payments/callback`
 *      authenticated by a `payment`-scope IntegrationKey; settlement
 *      rides `ChargeService::recordGatewayPayment` — the cashier
 *      path's invariants (V-8 idempotency by provider_ref →
 *      client_ref, due-cap, sponsor guards) with a NULL
 *      cashier_shift_id — F-6 binds humans, not channels.
 *
 *  dhis2_pushes — the audit trail of monthly dataValueSet pushes
 *      to the MoH DHIS2 endpoint (B14.10's payload, delivered by
 *      POST instead of a downloaded file). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('invoice_id')->constrained('invoices');
            $table->foreignId('patient_id')->nullable()->constrained('patients');
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);                 // e.g. 'mobile'
            $table->string('provider', 40);               // 'log' | 'generic_http'
            $table->string('provider_ref', 60);           // our ref the provider echoes back (idempotency)
            $table->string('provider_txn_ref', 80)->nullable(); // their txn id at callback time
            $table->enum('status', ['initiated', 'paid', 'failed', 'expired'])->default('initiated');
            $table->string('payer_phone', 30)->nullable();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('initiated_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->json('response')->nullable();          // raw provider acknowledgement/callback
            $table->timestamps();

            $table->unique(['company_id', 'provider_ref'], 'payreq_ref_unique');
            $table->index(['invoice_id', 'status']);
            $table->index(['status', 'initiated_at']);
        });

        Schema::create('dhis2_pushes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->nullable()->constrained('branches');
            $table->string('period', 7);                   // 'Y-m'
            $table->enum('status', ['sent', 'failed']);
            $table->unsignedInteger('datavalues')->default(0);
            $table->json('import_summary')->nullable();    // DHIS2 importSummary/importCount echo
            $table->string('error', 500)->nullable();
            $table->foreignId('pushed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('pushed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dhis2_pushes');
        Schema::dropIfExists('payment_requests');
    }
};
