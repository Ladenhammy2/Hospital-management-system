<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.4 — Doctor profiles: the clinical layer on a staff record.
// One profile per staff member (staff.designation.is_clinical gates
// eligibility); appointments (B2.x) book against this row. Carries
// specialty + sub-specialty, council registration, consultation fee,
// a default clinic/room and order/prescribe/admit rights.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30); // provider code — identity (names can repeat)
            $table->string('name'); // display name, e.g. "Dr. Jane Mwangi"
            $table->text('description')->nullable();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignId('specialty_id')->constrained()->restrictOnDelete();
            $table->foreignId('sub_specialty_id')->nullable()
                ->constrained('specialties')->nullOnDelete();
            $table->foreignId('council_id')->nullable()
                ->constrained('professional_councils')->nullOnDelete();
            $table->string('registration_number', 50)->nullable(); // council reg no.
            $table->decimal('consultation_fee', 12, 2)->nullable();
            $table->foreignId('clinic_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('can_order')->default(false); // lab / radiology orders
            $table->boolean('can_prescribe')->default(false);
            $table->boolean('has_admitting_rights')->default(false);
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'staff_id']); // one profile per staff
            $table->unique(['company_id', 'registration_number']);
        });

        // Facility scope: empty = available in every facility.
        Schema::create('doctor_profile_branch', function (Blueprint $table) {
            $table->foreignId('doctor_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['doctor_profile_id', 'branch_id'], 'doctor_profile_branch_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_profile_branch');
        Schema::dropIfExists('doctor_profiles');
    }
};
