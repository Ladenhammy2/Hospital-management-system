<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.5 — Doctor schedules: recurring weekly availability blocks a
// doctor profile offers. Times come either from a shift definition
// (A3.6) or explicit start/end; slot_length is the booking grain.
// B2.x computes appointment availability from these rows.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30); // schedule row identity — name is auto-derived
            $table->string('name')->nullable(); // display label, derived when blank
            $table->text('description')->nullable();
            $table->foreignId('doctor_profile_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week'); // 0 = Sunday … 6 = Saturday
            $table->foreignId('shift_definition_id')->nullable()
                ->constrained()->nullOnDelete(); // supplies the times when set
            $table->time('start_time')->nullable(); // custom window when no shift
            $table->time('end_time')->nullable();   // end <= start = overnight
            $table->unsignedSmallInteger('slot_length_minutes')->default(30);
            $table->foreignId('clinic_id')->constrained()->restrictOnDelete();
            $table->foreignId('room_id')->nullable()->constrained()->nullOnDelete();
            $table->date('valid_from')->nullable(); // effective window — null = ongoing
            $table->date('valid_to')->nullable();
            $table->boolean('skip_holidays')->default(true); // A3.8 respect
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'doctor_profile_id', 'day_of_week'], 'sched_doc_day_idx');
        });

        // Facility scope: empty = available in every facility.
        Schema::create('doctor_schedule_branch', function (Blueprint $table) {
            $table->foreignId('doctor_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['doctor_schedule_id', 'branch_id'], 'doctor_schedule_branch_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_schedule_branch');
        Schema::dropIfExists('doctor_schedules');
    }
};
