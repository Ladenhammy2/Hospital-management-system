<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B2.x — appointments (D-4 facility-owned, D-7 soft state, D-9
 *  controlled status, D-10 atomic numbers) plus the B2.5 SMS
 *  reminder queue. slot_key is the race-safe double-booking
 *  guard: unique per doctor+date+start while the row holds it —
 *  cancelled bookings release it by nulling the column. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('appointment_number', 32);
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('doctor_profile_id')->constrained('doctor_profiles');
            $table->foreignId('doctor_schedule_id')->nullable()->constrained('doctor_schedules');
            $table->foreignId('clinic_id')->constrained('clinics');
            $table->foreignId('room_id')->nullable()->constrained('rooms');
            $table->date('appointment_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('slot_key', 80)->nullable();
            $table->enum('status', [
                'scheduled', 'checked_in', 'in_consultation',
                'completed', 'cancelled', 'no_show',
            ])->default('scheduled');
            $table->enum('source', ['reception', 'walk_in', 'phone', 'portal'])
                ->default('reception');
            $table->enum('visit_type', ['OPD', 'IPD', 'Emergency'])->default('OPD');
            $table->decimal('consultation_fee', 12, 2)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('booked_by')->nullable()->constrained('users');
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamp('no_show_at')->nullable();
            $table->unsignedSmallInteger('reschedule_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'appointment_number']);
            $table->unique('slot_key');
            $table->index(['doctor_profile_id', 'appointment_date']);
            $table->index(['patient_id', 'appointment_date']);
            $table->index(['room_id', 'appointment_date']);
            $table->index(['branch_id', 'appointment_date', 'status']);
        });

        Schema::create('appointment_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('appointment_id')->constrained('appointments');
            $table->enum('channel', ['sms'])->default('sms');
            $table->string('phone', 32)->nullable();
            $table->enum('status', ['pending', 'sent', 'failed', 'skipped'])
                ->default('pending');
            $table->dateTime('scheduled_for');
            $table->timestamp('sent_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['appointment_id', 'channel', 'scheduled_for'], 'appt_reminder_unique');
            $table->index(['status', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_reminders');
        Schema::dropIfExists('appointments');
    }
};
