<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.11 — returns to supplier: goods leave the store back to the
 *  vendor (damage, expiry, recall, over-supply). Distinct from the
 *  GRN's qty_rejected — a dock refusal never enters stock; this is a
 *  POST-RECEIPT exit. Three tables keep the obligations honest:
 *
 *    supplier_returns              RTS- sequence (F-9); status machine
 *                                  draft → dispatched, draft → cancelled
 *                                  (D-9). Dispatch posts outward ledger
 *                                  legs and crystallises credit_total
 *                                  (D-8 snapshot of qty × cost paid).
 *    supplier_return_items         one row per returned line — batch-
 *                                  pinned like every outward movement,
 *                                  optional grn_item_id anchors the line
 *                                  to the receipt that brought the goods
 *                                  in (I-7 provenance + the returnable
 *                                  cap: qty_received − already returned);
 *                                  adjustment_reason_id carries the I-5
 *                                  mandatory reason (A8.22 master).
 *    supplier_credit_applications  settlement legs — the credit offsets
 *                                  supplier invoices (deposit_applications
 *                                  shape; F-10: applied total derives,
 *                                  never stored).
 *
 *  The money trail: a dispatched return is a claim on the supplier —
 *  apply it against unpaid SINVs, or close the remainder with a refund
 *  stamp / a Z-4 write-off. The three-way match is NOT touched: a return
 *  doesn't rewrite receipt history, the supplier's bill still matches
 *  the GRN — the credit settles the money afterwards. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('rts_number', 30);
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            // draft | dispatched | cancelled
            $table->string('status', 12)->default('draft');
            $table->string('note', 500)->nullable();
            $table->decimal('credit_total', 14, 2)->default(0);   // F-10 — Σ line values at dispatch
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            // Credit closers — stamped amounts equal the open remainder
            // at the moment they land (refund = supplier paid cash back;
            // write-off = Z-4 acceptance that nothing is coming).
            $table->decimal('refund_amount', 14, 2)->nullable();
            $table->string('refund_note', 300)->nullable();
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('refunded_at')->nullable();
            $table->decimal('writeoff_amount', 14, 2)->nullable();
            $table->string('writeoff_reason', 300)->nullable();
            $table->foreignId('writtenoff_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('writtenoff_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'rts_number'], 'srts_number_unique');
            $table->index(['company_id', 'status'], 'srts_status_idx');
            $table->index(['store_id', 'status'], 'srts_store_idx');
            $table->index(['supplier_id', 'status'], 'srts_supplier_idx');
        });

        Schema::create('supplier_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grn_item_id')->nullable()
                ->constrained('grn_items')->nullOnDelete();
            $table->foreignId('drug_id')->constrained()->restrictOnDelete();
            $table->foreignId('pharmacy_batch_id')->nullable()
                ->constrained('pharmacy_batches')->nullOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('line_value', 14, 2);                // qty × unit_cost — D-8
            $table->foreignId('adjustment_reason_id')->nullable()
                ->constrained('stock_adjustment_reasons')->nullOnDelete();
            $table->string('note', 300)->nullable();
            $table->foreignId('pharmacy_stock_movement_id')->nullable()
                ->constrained('pharmacy_stock_movements')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['supplier_return_id'], 'sri_return_idx');
            $table->index(['grn_item_id'], 'sri_grnitem_idx');
            $table->index(['drug_id'], 'sri_drug_idx');
        });

        Schema::create('supplier_credit_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('supplier_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['supplier_return_id'], 'sca_return_idx');
            $table->index(['supplier_invoice_id'], 'sca_sinv_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_credit_applications');
        Schema::dropIfExists('supplier_return_items');
        Schema::dropIfExists('supplier_returns');
    }
};
