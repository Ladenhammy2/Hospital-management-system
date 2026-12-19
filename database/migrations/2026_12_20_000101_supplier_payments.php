<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.4 — the cash-out leg: payments posted against matched supplier
 *  invoices. Mirrors the B9.3 payment vocabulary: posted|reversed
 *  statuses (F-1 — reversal, never delete), mandatory reversal reason
 *  (U-2), Z-4 second-user reversal, client_ref replay (V-8), and a
 *  gap-aware SPAY- sequence (F-9). `supplier_invoices.paid_total` is
 *  the maintained rollup — status rolls matched → paid at full cover. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->decimal('paid_total', 14, 2)->default(0)->after('total');
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained()->restrictOnDelete();
            $table->string('payment_number', 30);
            $table->decimal('amount', 14, 2);
            $table->string('method', 20);                  // cash | bank | cheque | mobile
            $table->string('reference', 60)->nullable();   // cheque no / bank ref / txn id
            $table->string('client_ref', 64)->nullable();  // V-8 idempotency key
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->string('status', 12)->default('posted'); // posted | reversed
            $table->string('reversed_reason', 300)->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'payment_number'], 'spay_number_unique');
            $table->unique(['supplier_invoice_id', 'client_ref'], 'spay_client_ref_unique');
            $table->index(['branch_id', 'status', 'paid_at'], 'spay_branch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payments');
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->dropColumn('paid_total');
        });
    }
};
