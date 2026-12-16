<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // B1.7 — patient documents (ID copies, referral letters, consent
        // forms…). Files live on the private disk (V-7); this row is the
        // audited metadata. Facility-owned like the patient (D-4).
        Schema::create('patient_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();

            $table->string('doc_type', 30); // id_copy | referral_letter | consent_form | insurance_card | lab_result | imaging | other
            $table->string('title', 150);
            $table->string('notes', 500)->nullable();

            $table->string('path'); // private-disk relative path
            $table->string('original_name', 190);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');

            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes(); // D-7 — never hard-delete once used

            $table->index(['patient_id', 'doc_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_documents');
    }
};
