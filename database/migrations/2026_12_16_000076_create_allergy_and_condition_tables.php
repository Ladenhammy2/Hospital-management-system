<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.5 — the patient-level safety lists (C-1 identification, C-2
 *  the prescription check's data source): allergens + reaction
 *  severities as thin masters (A5.7 / A5.8), then the two lists
 *  hanging off the patient — patient_allergies and
 *  patient_conditions. Patient-scoped, not visit-scoped: an allergy
 *  recorded on visit one warns every visit after it. */
return new class extends Migration
{
    public function up(): void
    {
        // A5.7 — the allergen catalogue (penicillin, latex, peanuts…).
        // category splits drug allergies from the rest — B5.6's C-2
        // check only fires on category='drug'.
        Schema::create('allergens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('category', 20)->default('other'); // drug|food|environment|contact|other
            $table->string('description', 1000)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('allergen_branch', function (Blueprint $table) {
            $table->foreignId('allergen_id')->constrained('allergens')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['allergen_id', 'branch_id']);
        });

        // A5.8 — reaction severity vocabulary (mild → life-threatening).
        Schema::create('reaction_severities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('reaction_severity_branch', function (Blueprint $table) {
            $table->foreignId('reaction_severity_id')->constrained('reaction_severities')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['reaction_severity_id', 'branch_id'], 'reaction_severity_branch_pk');
        });

        // B5.5a — the allergy list. Allergen is catalogue-driven
        // (A5.7); other_allergen is the free-text escape for a
        // substance nobody has catalogued yet — one of the two is
        // required, never both blank.
        Schema::create('patient_allergies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('allergen_id')->nullable()->constrained('allergens')->nullOnDelete();
            $table->string('other_allergen', 100)->nullable();
            $table->string('reaction', 200)->nullable();
            $table->foreignId('severity_id')->nullable()->constrained('reaction_severities')->nullOnDelete();
            $table->date('noted_on')->nullable();
            $table->string('status', 20)->default('active'); // active|resolved
            $table->string('note', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'status']);
            $table->index(['branch_id', 'status']);
        });

        // B5.5b — the chronic condition list. `code` is a free ICD
        // string until B5.4 lands the A5.5 catalogue; the name is
        // what every surface actually displays.
        Schema::create('patient_conditions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('patient_id')->constrained('patients');
            $table->string('name', 150);
            $table->string('code', 20)->nullable();
            $table->date('diagnosed_on')->nullable();
            $table->string('status', 20)->default('active'); // active|controlled|resolved
            $table->string('note', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'status']);
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_conditions');
        Schema::dropIfExists('patient_allergies');
        Schema::dropIfExists('reaction_severity_branch');
        Schema::dropIfExists('reaction_severities');
        Schema::dropIfExists('allergen_branch');
        Schema::dropIfExists('allergens');
    }
};
