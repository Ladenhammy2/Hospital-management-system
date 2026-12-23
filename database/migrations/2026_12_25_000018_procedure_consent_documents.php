<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.11 — scanned consent forms on a procedure line: stored path +
 *  uploader metadata, soft-deleted (the binary stays on the private
 *  disk as retained evidence). Mirrors `imaging_report_images`. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procedure_consent_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('procedure_order_item_id')->constrained('procedure_order_items')->cascadeOnDelete();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 60);
            $table->unsignedBigInteger('size_bytes');
            $table->foreignId('uploaded_by')->constrained('users');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('procedure_order_item_id', 'procedure_consent_docs_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_consent_documents');
    }
};
