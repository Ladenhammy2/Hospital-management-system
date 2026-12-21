<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.10 — stock take / physical count. The document chain keeps the
 *  reconciliation honest:
 *
 *    stock_takes        STK- sequence (F-9); status machine
 *                       open → submitted → approved, open|submitted →
 *                       cancelled (D-9). One ACTIVE take per store.
 *    stock_take_items   one row per store batch at snapshot —
 *                       system_qty is frozen at create; counted_qty is
 *                       what the counter found; variance_qty =
 *                       counted − system set at submit. Found stock not
 *                       in the snapshot joins with system_qty = 0 and
 *                       pharmacy_batch_id = null until approval creates
 *                       the batch.
 *
 *  Z-4 — the counter (submitted_by) can never approve; a supervisor
 *  posts the variance adjustments (B10.10S override stamps the audit).
 *  Each non-zero variance line posts an 'adjustment' movement tagged
 *  source_type='stock_take_item' so the ledger deep-links back to the
 *  count sheet (I-7). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_takes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('take_number', 30);
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->string('status', 12)->default('open');
            $table->string('note', 500)->nullable();
            $table->foreignId('adjustment_reason_id')->nullable()
                ->constrained('stock_adjustment_reasons')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'take_number'], 'stk_number_unique');
            $table->index(['company_id', 'status'], 'stk_status_idx');
            $table->index(['store_id', 'status'], 'stk_store_idx');
        });

        Schema::create('stock_take_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_take_id')->constrained()->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->restrictOnDelete();
            $table->foreignId('pharmacy_batch_id')->nullable()
                ->constrained('pharmacy_batches')->nullOnDelete();
            $table->string('batch_no', 60);
            $table->date('expires_at')->nullable();
            $table->decimal('system_qty', 14, 2);
            $table->decimal('counted_qty', 14, 2)->nullable();
            $table->decimal('variance_qty', 14, 2)->nullable();
            $table->boolean('posted')->default(false);
            $table->timestamps();

            $table->index(['stock_take_id', 'drug_id'], 'stki_take_drug_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_take_items');
        Schema::dropIfExists('stock_takes');
    }
};
