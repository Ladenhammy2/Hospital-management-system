<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // B1.5 — next-of-kin / guarantor contacts. The registration-time
        // primary NOK still lives inline on patients (nok_*); this table
        // holds the full contact list — additional NOKs, guardians who
        // may consent, and guarantors who accept financial liability.
        // is_primary contacts write back through to patients.nok_* so
        // the single-source primary stays on the patient row.
        Schema::create('patient_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();

            $table->string('name', 150);
            $table->foreignId('relationship_type_id')->nullable()->constrained('relationship_types')->nullOnDelete();
            $table->string('phone', 40);
            $table->string('alt_phone', 40)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('address', 190)->nullable();

            $table->boolean('is_primary')->default(false);   // syncs patients.nok_*
            $table->boolean('is_guardian')->default(false);  // may consent (minors etc.)
            $table->boolean('is_guarantor')->default(false); // financial liability

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes(); // D-7

            $table->index(['patient_id', 'is_primary']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_contacts');
    }
};
