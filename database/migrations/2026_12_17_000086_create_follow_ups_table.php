<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.12 — follow-up / review scheduling from the consultation.
 *   `follow_ups` is the clinical recommendation anchored on the
 *   encounter (D-2): "review in 2 weeks — wound check". When the
 *   patient is actually slotted, `appointment_id` links the real B2.x
 *   booking (source `consult`) and status moves planned → booked;
 *   a linked appointment completing is the "done" read. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('fol_number', 30);             // FUP-000001 — D-10
            $table->date('review_date');
            $table->unsignedSmallInteger('interval_days')->nullable(); // "in 14 d" quick-pick
            $table->string('reason', 300);
            $table->string('instructions', 1000)->nullable();
            $table->foreignId('doctor_profile_id')->nullable()
                ->constrained('doctor_profiles')->nullOnDelete();
            $table->string('status', 20)->default('planned'); // planned | booked | cancelled
            $table->foreignId('appointment_id')->nullable()
                ->constrained('appointments')->nullOnDelete();
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('visit_id')->constrained('visits');
            $table->foreignId('encounter_id')->constrained('encounters'); // D-2
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'fol_number']);
            $table->index(['encounter_id', 'status']);
            $table->index(['patient_id', 'review_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_ups');
    }
};
