<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A9.5 — consultation fee schedules. A row prices a doctor's consult
 *  for a (clinic, visit_type, patient_category) triple — every dim
 *  NULL-able = wildcard. Booking resolves the most-specific match;
 *  no match falls back to doctor_profiles.consultation_fee (F-2 — the
 *  resolved amount snapshots onto the appointment at book time). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consultation_fee_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('doctor_profile_id')->constrained()->cascadeOnDelete();
            $t->foreignId('clinic_id')->nullable()->constrained()->nullOnDelete();
            $t->string('visit_type', 20)->nullable();          // appointment|walk_in|emergency — NULL = any
            $t->foreignId('patient_category_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('fee', 12, 2);
            $t->unsignedInteger('display_order')->default(0);
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();

            $t->index(['doctor_profile_id', 'active'], 'cfs_doctor_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultation_fee_schedules');
    }
};
