<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B9.7 — refunds: the pay-out leg for credit balances (returns leave
 *  paid_total > total). Mirrors the payments vocabulary: posted|reversed
 *  statuses (F-1 — reversal, never delete), mandatory reason at issue
 *  AND at reversal, Z-4 second-user reversal, client_ref for V-8
 *  replay, printed_count for the F-9 voucher. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('refund_number', 30);
            $table->decimal('amount', 12, 2);
            $table->string('method', 30)->default('cash');   // cash|mobile|card|bank
            $table->string('reference', 60)->nullable();
            $table->string('client_ref', 64)->nullable();
            $table->string('reason', 300);
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('refunded_at')->nullable();
            $table->string('status', 12)->default('posted');  // posted | reversed
            $table->string('reversed_reason', 300)->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedSmallInteger('printed_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'refund_number'], 'refund_number_unique');
            $table->unique(['invoice_id', 'client_ref'], 'refund_client_ref_unique'); // V-8
            $table->index(['branch_id', 'status', 'created_at'], 'refund_queue_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
