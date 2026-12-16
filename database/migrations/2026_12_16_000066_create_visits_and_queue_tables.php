<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B3.1 — visits (the clinical encounter a check-in opens) plus the
 *  queue machinery every new visit joins on arrival.
 *
 *  visits: facility-owned (D-4), soft state (D-7), controlled status
 *  list (D-9), atomic VIS number (D-10). `open_key` is the race-safe
 *  one-open-visit guard: it holds patient_id while the visit is live
 *  and is nulled on completed/cancelled — the unique index serialises
 *  concurrent check-ins of the same patient (MySQL allows many NULLs).
 *
 *  queue_tokens: a visit's slot in one service-point queue for a day;
 *  number issued atomically through queue_counters' row lock. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('visit_number', 32);
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('appointment_id')->nullable()->constrained('appointments');
            $table->foreignId('doctor_profile_id')->nullable()->constrained('doctor_profiles');
            $table->enum('visit_type', ['appointment', 'walk_in', 'emergency']);
            $table->enum('status', [
                'waiting_triage', 'in_triage', 'waiting_doctor',
                'in_consultation', 'completed', 'cancelled',
            ])->default('waiting_triage');
            $table->string('check_in_notes', 500)->nullable();
            $table->unsignedBigInteger('open_key')->nullable();
            $table->timestamp('arrived_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->string('cancellation_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'visit_number']);
            $table->unique('appointment_id');
            $table->unique('open_key');
            $table->index(['patient_id', 'status']);
            $table->index(['branch_id', 'arrived_at', 'status']);
        });

        Schema::create('queue_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('visit_id')->constrained('visits');
            $table->enum('service_point', [
                'triage', 'consultation', 'lab', 'radiology', 'pharmacy', 'billing',
            ]);
            $table->unsignedInteger('token_number');
            $table->date('queue_date');
            $table->enum('status', [
                'waiting', 'called', 'in_service', 'done', 'skipped', 'no_answer',
            ])->default('waiting');
            $table->timestamp('called_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['branch_id', 'service_point', 'queue_date', 'token_number'], 'queue_token_daily');
            $table->index(['visit_id', 'status']);
            $table->index(['branch_id', 'queue_date', 'service_point', 'status'], 'queue_board');
        });

        Schema::create('queue_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->enum('service_point', [
                'triage', 'consultation', 'lab', 'radiology', 'pharmacy', 'billing',
            ]);
            $table->date('queue_date');
            $table->unsignedInteger('counter')->default(0);
            $table->timestamps();

            $table->unique(['branch_id', 'service_point', 'queue_date'], 'queue_counter_daily');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_counters');
        Schema::dropIfExists('queue_tokens');
        Schema::dropIfExists('visits');
    }
};
