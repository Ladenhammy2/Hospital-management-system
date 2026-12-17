<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.11 — medical certificates / sick notes issued from the
 *   consultation.
 *   A5.17 certificate_templates — the boilerplate vocabulary a
 *                             certificate is drafted from (title +
 *                             body skeleton); the issued document keeps
 *                             its own copy so template edits never
 *                             rewrite issued paperwork.
 *   medical_certificates      — the issued document: `encounter_id`
 *                             anchors it on the consultation (D-2),
 *                             `cert_number` is the D-10 identity,
 *                             `diagnosis_snapshot` freezes what the
 *                             certificate disclosed at issue, status
 *                             moves issued → cancelled only (D-9). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 120);
            $table->string('cert_type', 30);              // sick_leave | fitness | attendance | other
            $table->text('body_template')->nullable();    // boilerplate the issuer may edit
            $table->unsignedSmallInteger('default_days')->nullable();
            $table->string('description', 1000)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('certificate_template_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_template_id')->constrained('certificate_templates')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['certificate_template_id', 'branch_id'], 'cert_template_branch_unique');
        });

        Schema::create('medical_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('cert_number', 30);            // CERT-000001 — D-10
            $table->string('cert_type', 30);
            $table->string('title', 120);
            $table->text('body');
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->foreignId('certificate_template_id')->nullable()
                ->constrained('certificate_templates')->nullOnDelete();
            $table->json('diagnosis_snapshot')->nullable(); // what was disclosed, frozen at issue
            $table->string('status', 20)->default('issued'); // issued | cancelled
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('visit_id')->constrained('visits');
            $table->foreignId('encounter_id')->constrained('encounters'); // D-2
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'cert_number']);
            $table->index(['encounter_id', 'status']);
            $table->index(['patient_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_certificates');
        Schema::dropIfExists('certificate_template_branch');
        Schema::dropIfExists('certificate_templates');
    }
};
