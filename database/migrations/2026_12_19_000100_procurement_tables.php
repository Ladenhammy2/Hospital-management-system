<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.1–B10.4 — procurement document chain:
 *
 *   purchase_requisitions(+_items)  B10.1 — store asks for stock;
 *                                   Z-4: approver ≠ requester.
 *   purchase_orders(+_items)        B10.2 — the supplier commitment;
 *                                   Z-4/Z-5 approval with limit_value;
 *                                   `total` is DERIVED (F-10), status
 *                                   rolls via received_qty rollup (D-9).
 *   goods_received_notes(+items)    B10.3 — posting one calls
 *                                   PharmacyStockService::receiveLocked
 *                                   per line — ledger/FEFO/I-10 inherit;
 *                                   posted GRNs are immutable (F-1).
 *   supplier_invoices(+items)       B10.4 — the supplier's bill entered
 *                                   for the I-7 three-way match against
 *                                   PO lines + GRN receipts; variance
 *                                   needs a B10.4 approve sign-off.
 *                                   The pay-out leg defers to B9.8-era AP.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- B10.1 — purchase requisition ----------
        Schema::create('purchase_requisitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('requisition_number', 30);
            $table->date('needed_by')->nullable();
            // draft | submitted | approved | rejected | converted
            $table->string('status', 16)->default('draft');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('reject_reason', 300)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'requisition_number'], 'prq_number_unique');
            $table->index(['branch_id', 'status', 'created_at'], 'prq_queue_idx');
        });

        Schema::create('purchase_requisition_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('purchase_requisition_id')->constrained()->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->string('note', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['purchase_requisition_id'], 'pri_req_idx');
        });

        // ---------- B10.2 — purchase order ----------
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('po_number', 30);
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('purchase_requisition_id')->nullable()
                ->constrained('purchase_requisitions')->nullOnDelete();
            $table->date('expected_on')->nullable();
            // draft | pending_approval | approved | sent | part_received |
            // received | closed | cancelled
            $table->string('status', 16)->default('draft');
            $table->decimal('total', 14, 2)->default(0); // F-10 — derived
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'po_number'], 'po_number_unique');
            $table->index(['branch_id', 'status', 'created_at'], 'po_queue_idx');
            $table->index(['supplier_id', 'status'], 'po_supplier_idx');
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 14, 2);           // F-10 — qty × price
            $table->decimal('received_qty', 12, 3)->default(0); // GRN rollup
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['purchase_order_id'], 'poi_po_idx');
            $table->index(['drug_id'], 'poi_drug_idx');
        });

        // ---------- B10.3 — goods received note ----------
        Schema::create('goods_received_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('grn_number', 30);
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->string('status', 12)->default('posted');   // posted — F-1 immutable
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'grn_number'], 'grn_number_unique');
            $table->index(['purchase_order_id'], 'grn_po_idx');
            $table->index(['branch_id', 'received_at'], 'grn_branch_idx');
        });

        Schema::create('grn_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('goods_received_note_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->nullable()
                ->constrained('purchase_order_items')->nullOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->string('batch_no', 60);
            $table->date('expires_at')->nullable();
            $table->decimal('qty_ordered', 12, 3)->default(0);
            $table->decimal('qty_received', 12, 3);
            $table->decimal('qty_rejected', 12, 3)->default(0);
            $table->string('reject_reason', 300)->nullable();
            $table->decimal('unit_cost', 12, 2)->nullable(); // I-8 gated on display
            $table->foreignId('pharmacy_stock_movement_id')->nullable()
                ->constrained('pharmacy_stock_movements')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['goods_received_note_id'], 'gi_grn_idx');
            $table->index(['purchase_order_item_id'], 'gi_poitem_idx');
        });

        // ---------- B10.4 — supplier invoice (match leg; pay-out deferred) ----------
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('sinv_number', 30);
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()
                ->constrained('purchase_orders')->nullOnDelete();
            $table->string('invoice_no', 60);                // supplier's own number
            $table->date('invoice_date');
            $table->decimal('total', 14, 2)->default(0);     // F-10 — derived
            // pending_match | matched | variance | paid | cancelled
            $table->string('status', 16)->default('pending_match');
            $table->json('match_detail')->nullable();        // variance breakdown
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'sinv_number'], 'sinv_number_unique');
            $table->unique(['company_id', 'supplier_id', 'invoice_no'], 'sinv_supplier_no_unique');
            $table->index(['branch_id', 'status'], 'sinv_branch_idx');
        });

        Schema::create('supplier_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->nullable()
                ->constrained('purchase_order_items')->nullOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 14, 2);
            // matched | qty_variance | price_variance | unmatched
            $table->string('match_status', 16)->default('unmatched');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['supplier_invoice_id'], 'sii_inv_idx');
            $table->index(['purchase_order_item_id'], 'sii_poitem_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_items');
        Schema::dropIfExists('supplier_invoices');
        Schema::dropIfExists('grn_items');
        Schema::dropIfExists('goods_received_notes');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('purchase_requisition_items');
        Schema::dropIfExists('purchase_requisitions');
    }
};
