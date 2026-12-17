<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B6 phase 1 — the specimen lifecycle. A `lab_samples` row is one
 *  physical tube: the LAB- accession (D-10), what it's drawn into
 *  (specimen/container), how (collection method), who drew and who
 *  accepted it, and — when refused — the A6.16 reason that sends its
 *  covered tests back to `ordered` for recollection.
 *
 *  `lab_sample_items` is the covering pivot: one draw serves every
 *  order item sharing its specimen type, and an item keeps its full
 *  collection history (a second sample after a rejection is a second
 *  pivot row — attempts stay auditable). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('accession_number', 20);
            $table->foreignId('lab_order_id')->constrained('lab_orders')->cascadeOnDelete();
            $table->foreignId('specimen_type_id')->nullable()->constrained('specimen_types')->nullOnDelete();
            $table->foreignId('container_id')->nullable()->constrained('specimen_containers')->nullOnDelete();
            $table->foreignId('collection_method_id')->nullable()->constrained('collection_methods')->nullOnDelete();
            $table->string('status', 12)->default('collected');   // collected → received | rejected
            $table->foreignId('collected_by')->constrained('users');
            $table->timestamp('collected_at');
            $table->foreignId('received_by')->nullable()->constrained('users');
            $table->timestamp('received_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users');
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('rejection_reason_id')->nullable()->constrained('rejection_reasons')->nullOnDelete();
            $table->string('rejection_note', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'accession_number']);
            $table->index(['branch_id', 'status', 'collected_at'], 'lab_samples_bench');
        });

        Schema::create('lab_sample_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_sample_id')->constrained('lab_samples')->cascadeOnDelete();
            $table->foreignId('lab_order_item_id')->constrained('lab_order_items')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['lab_sample_id', 'lab_order_item_id'], 'lab_sample_items_unique');
            $table->index('lab_order_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_sample_items');
        Schema::dropIfExists('lab_samples');
    }
};
