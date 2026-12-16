<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B3.6 — referrals: the tracking record for sending a patient
 *  elsewhere (out) or receiving one (in). One table, direction-
 *  discriminated; `referrer_id` links the external party to the A4.16
 *  referrers master (facilities we send to / receive from), with a
 *  free-text facility_name for parties not yet in the master.
 *
 *  Facility-owned (D-4), soft state (D-7), controlled status list
 *  (D-9), atomic REF number (D-10). NOT the letter itself — the
 *  doctor's document is B5.10; this is the registry: who went where,
 *  why, and what came back. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('referral_number', 32);
            $table->enum('direction', ['in', 'out']);
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('visit_id')->nullable()->constrained('visits');
            $table->foreignId('referrer_id')->nullable()->constrained('referrers');
            $table->string('facility_name', 150)->nullable();
            $table->foreignId('specialty_id')->nullable()->constrained('specialties');
            $table->enum('urgency', ['routine', 'urgent', 'emergency'])->default('routine');
            $table->string('reason', 500);
            $table->text('clinical_summary')->nullable();
            $table->enum('status', [
                'draft', 'sent', 'accepted', 'rejected', 'completed', 'cancelled',
            ])->default('draft');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('response_note', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->string('cancellation_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'referral_number']);
            $table->index(['branch_id', 'direction', 'status']);
            $table->index(['patient_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
    }
};
