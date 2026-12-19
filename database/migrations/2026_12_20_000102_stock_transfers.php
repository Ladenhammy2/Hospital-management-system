<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.7 — inter-store stock transfers. The document chain keeps the
 *  custody handoff honest:
 *
 *    stock_transfers        TRN- sequence (F-9); status machine
 *                           draft → dispatched → received|part_received,
 *                           draft → cancelled (D-9)
 *    stock_transfer_items   one row per drug — requested / dispatched /
 *                           received qty rollups
 *    stock_transfer_legs    one row per SOURCE BATCH picked at dispatch —
 *                           carries batch_no + expiry + unit_cost so the
 *                           destination receives the same batch identity
 *                           (I-2) and cost provenance; links both sides'
 *                           movements via source_type='stock_transfer_leg'
 *
 *  Custody SoD: the dispatcher decrements the source store (I-9 source
 *  access), a DIFFERENT user confirms receipt at the destination (Z-4,
 *  overridable by B10.7S holders). Shortages post as destination
 *  write-off movements with a mandatory reason (I-5) — nothing hangs
 *  in transit unaccounted, and the I-10 controlled register gets legs
 *  on both sides automatically via postLocked. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('trn_number', 30);
            $table->foreignId('source_store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('destination_store_id')->constrained('stores')->restrictOnDelete();
            $table->string('status', 14)->default('draft');
            $table->string('note', 500)->nullable();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'trn_number'], 'trn_number_unique');
            $table->index(['company_id', 'status'], 'trn_status_idx');
            $table->index(['source_store_id', 'status'], 'trn_source_idx');
            $table->index(['destination_store_id', 'status'], 'trn_dest_idx');
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained()->restrictOnDelete();
            $table->decimal('qty_requested', 14, 3);
            $table->decimal('qty_dispatched', 14, 3)->default(0);
            $table->decimal('qty_received', 14, 3)->default(0);
            $table->timestamps();

            $table->index('drug_id', 'sti_drug_idx');
        });

        Schema::create('stock_transfer_legs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_pharmacy_batch_id')->nullable()
                ->constrained('pharmacy_batches')->nullOnDelete();
            $table->foreignId('destination_pharmacy_batch_id')->nullable()
                ->constrained('pharmacy_batches')->nullOnDelete();
            $table->string('batch_no', 60);
            $table->date('expires_at')->nullable();
            $table->decimal('unit_cost', 14, 4)->nullable();
            $table->decimal('qty_dispatched', 14, 3);
            $table->decimal('qty_received', 14, 3)->default(0);
            $table->foreignId('shortage_reason_id')->nullable()
                ->constrained('stock_adjustment_reasons')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_legs');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
    }
};
