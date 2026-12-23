<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.8 — the structured operative record: one versioned document per
 *  procedure item (doc_type `op_note`; `anaesthesia` is the second kind
 *  for lines under regional/sedation/general). Lifecycle mirrors
 *  imaging_reports: draft (author's working copy) → final (submitted
 *  for approval) → amended (superseded by a correction row — the body
 *  is never edited in place, C-5). `approved_at` is the visibility
 *  gate: nothing is chart-visible or printable before it (C-6 analogue),
 *  and recorder ≠ approver is enforced by the service (Z-4 SoD). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procedure_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('procedure_order_item_id')->constrained('procedure_order_items')->cascadeOnDelete();
            $table->string('doc_type', 12)->default('op_note'); // op_note | anaesthesia
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('amends_id')->nullable()->constrained('procedure_records')->nullOnDelete();
            $table->string('amendment_reason', 300)->nullable();
            $table->string('status', 12)->default('draft');   // draft → final → amended
            $table->text('technique')->nullable();   // op note: anaesthesia+positioning+steps | anaes: agents/airway/course
            $table->text('findings')->nullable();    // op note: operative findings            | anaes: vitals course
            $table->text('outcome')->nullable();     // op note: assessment + plan             | anaes: recovery status
            $table->text('complications')->nullable();
            $table->foreignId('reported_by')->constrained('users');
            $table->timestamp('reported_at');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->timestamp('approved_at')->nullable();
            $table->string('rejected_reason', 300)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // C-5 — the version chain is unique per (item, doc_type).
            $table->unique(['procedure_order_item_id', 'doc_type', 'version'], 'procedure_records_item_doc_version');
            $table->index(['procedure_order_item_id', 'doc_type'], 'procedure_records_item_doc');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_records');
    }
};
