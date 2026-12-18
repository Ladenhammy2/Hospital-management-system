<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B7 phase 1 — the radiology report engine, mirroring lab_results.
 *
 *  `imaging_reports` — one report per study line, versioned (C-5):
 *  the live row runs draft → final → amended (superseded); a
 *  correction is a NEW row (version+1, amends_id → the row it
 *  corrects, amendment_reason mandatory). Dictation and approval are
 *  two separate stamps — reported ≠ approved is enforced in the
 *  service (Z-4 SoD); `approved_at` is the visibility gate: the chart
 *  and the print only ever see approved versions (C-6 analogue).
 *  A rejected report falls back to `draft` with `rejected_reason`
 *  recorded — the item drops to `performed` for re-dictation.
 *
 *  `imaging_report_images` — B7.4 attachments on a report: stored
 *  path + the uploader's original filename/mime/size, soft-deleted,
 *  tenant-scoped. The binary lives off the web root; downloads go
 *  through a scoped route (S-4).
 *
 *  `imaging_order_items` gains the radiographer stamps: scheduled_for
 *  (the booked slot), performed_by/at + perform_note (C-9 — the
 *  performing clinician is always shown). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imaging_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('imaging_order_item_id')->constrained('imaging_order_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('amends_id')->nullable()->constrained('imaging_reports')->nullOnDelete();
            $table->string('amendment_reason', 300)->nullable();
            $table->string('status', 12)->default('draft');   // draft → final → amended
            $table->text('technique')->nullable();
            $table->text('findings')->nullable();
            $table->text('impression')->nullable();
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

            $table->unique(['imaging_order_item_id', 'version'], 'imaging_reports_item_version');
            $table->index(['branch_id', 'status', 'reported_at'], 'imaging_reports_desk');
        });

        Schema::create('imaging_report_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('imaging_report_id')->constrained('imaging_reports')->cascadeOnDelete();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 60);
            $table->unsignedBigInteger('size_bytes');
            $table->foreignId('uploaded_by')->constrained('users');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('imaging_report_id', 'imaging_report_images_report');
        });

        Schema::table('imaging_order_items', function (Blueprint $table) {
            $table->timestamp('scheduled_for')->nullable()->after('diagnosis_id');
            $table->foreignId('scheduled_by')->nullable()->after('scheduled_for')->constrained('users');
            $table->foreignId('performed_by')->nullable()->after('scheduled_by')->constrained('users');
            $table->timestamp('performed_at')->nullable()->after('performed_by');
            $table->string('perform_note', 300)->nullable()->after('performed_at');
        });
    }

    public function down(): void
    {
        Schema::table('imaging_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scheduled_by');
            $table->dropConstrainedForeignId('performed_by');
            $table->dropColumn(['scheduled_for', 'performed_at', 'perform_note']);
        });
        Schema::dropIfExists('imaging_report_images');
        Schema::dropIfExists('imaging_reports');
    }
};
