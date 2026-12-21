<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.1 / D-2 — the Encounter: the clinical layer between Visit and
 *  every artifact the doctor produces. Patient → Visit → Encounter;
 *  orders, notes, diagnoses, prescriptions and results hang off the
 *  encounter (B5.3+). An OPD visit carries one outpatient encounter;
 *  IPD will carry several — that's the extension point, not a rewrite. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encounters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('visit_id')->constrained('visits');
            $table->string('encounter_type', 20)->default('outpatient'); // outpatient | inpatient | emergency
            $table->foreignId('doctor_profile_id')->nullable()->constrained('doctor_profiles')->nullOnDelete();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['visit_id', 'encounter_type']);
            $table->index(['branch_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('encounters');
    }
};
