<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A7.4 — imaging report templates: section boilerplate the
 *  radiologist applies at dictation time. Optionally modality-bound
 *  (a chest template only offers itself on X-ray/US studies); a null
 *  modality is the generic fallback. Templates are copied into the
 *  draft — reports keep no FK, so a template edit never rewrites
 *  signed history (C-5 safe by construction). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imaging_report_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->foreignId('imaging_modality_id')->nullable()
                ->constrained('imaging_modalities')->nullOnDelete();
            $table->text('technique_template')->nullable();
            $table->text('findings_template')->nullable();
            $table->text('impression_template')->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('imaging_report_template_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_report_template_id')
                ->constrained('imaging_report_templates')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['imaging_report_template_id', 'branch_id'], 'imaging_report_template_branch_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imaging_report_template_branch');
        Schema::dropIfExists('imaging_report_templates');
    }
};
