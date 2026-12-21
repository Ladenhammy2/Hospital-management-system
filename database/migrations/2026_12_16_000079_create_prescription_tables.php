<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.6 — prescription entry.
 *   A8.3 drugs          — the medicine catalogue (+ form, strength,
 *                         controlled C-8, pregnancy_caution) linked to
 *                         the A5.7 allergens it can trigger (drug_allergen —
 *                         the mechanism the C-2 check reads).
 *   A8.6/A8.7/A8.9      — the vocab masters structured doses reference
 *                         (C-3: no free-text doses).
 *   prescriptions       — the document: draft → signed → dispensed
 *                         (B8 owns that step) | cancelled. C-9 prescriber.
 *   prescription_items  — structured dose lines + the stamped safety
 *                         flags (allergy_conflict, pregnancy_flag,
 *                         unchecked free-text) + override_reason. */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            ['dosage_forms', 'dosage_form'],           // A8.6 — tab, cap, syrup, injection…
            ['administration_routes', 'administration_route'], // A8.7 — PO, IM, IV, topical…
        ] as [$t, $singular]) {
            Schema::create($t, function (Blueprint $table) {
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

            Schema::create($t.'_branch', function (Blueprint $table) use ($t, $singular) {
                $table->id();
                $table->foreignId("{$singular}_id")->constrained($t)->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(["{$singular}_id", 'branch_id'], "{$singular}_branch_unique");
            });
        }

        // A8.9 — frequencies carry times_per_day for quantity math.
        Schema::create('frequencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->unsignedTinyInteger('times_per_day')->nullable(); // OD=1, BID=2, TDS=3, QID=4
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

        Schema::create('frequency_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('frequency_id')->constrained('frequencies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['frequency_id', 'branch_id']);
        });

        // A8.3 — the medicine catalogue.
        Schema::create('drugs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->foreignId('dosage_form_id')->nullable()->constrained('dosage_forms')->nullOnDelete();
            $table->string('strength', 60)->nullable();            // '500mg', '250mg/5ml'
            $table->boolean('controlled')->default(false);          // C-8 / A8.18 flag on the row
            $table->boolean('pregnancy_caution')->default(false);   // C-2 pregnancy check input
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'name']);
        });

        Schema::create('drug_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['drug_id', 'branch_id']);
        });

        // Which allergens a drug can trigger — the C-2 join table.
        Schema::create('drug_allergen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->foreignId('allergen_id')->constrained('allergens')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['drug_id', 'allergen_id']);
        });

        Schema::create('prescriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('encounter_id')->constrained('encounters');
            $table->foreignId('prescriber_id')->nullable()->constrained('users')->nullOnDelete(); // C-9
            $table->string('status', 12)->default('draft'); // draft | signed | cancelled | dispensed
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['encounter_id', 'status']);
            $table->index(['branch_id', 'status', 'created_at']); // B8.1 prescription queue reads this
        });

        Schema::create('prescription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('prescription_id')->constrained('prescriptions');
            $table->foreignId('drug_id')->nullable()->constrained('drugs')->nullOnDelete();
            $table->string('other_drug', 200)->nullable(); // free-text escape — unchecked
            $table->decimal('dose_amount', 10, 2);         // C-3 — explicit everywhere
            $table->string('dose_unit', 15);
            $table->foreignId('frequency_id')->nullable()->constrained('frequencies')->nullOnDelete();
            $table->unsignedSmallInteger('duration_days');
            $table->decimal('quantity', 10, 2);
            $table->string('quantity_unit', 15);
            $table->foreignId('route_id')->nullable()->constrained('administration_routes')->nullOnDelete();
            $table->string('sig', 300)->nullable();        // extra instruction text ('after food')
            $table->foreignId('diagnosis_id')->nullable()->constrained('diagnoses')->nullOnDelete(); // indication link
            $table->boolean('allergy_conflict')->default(false);
            $table->boolean('pregnancy_flag')->default(false);
            $table->boolean('unchecked')->default(false);  // free-text — no formulary check possible
            $table->string('override_reason', 300)->nullable(); // C-2 reasoned override, stamped at sign
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['prescription_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_items');
        Schema::dropIfExists('prescriptions');
        Schema::dropIfExists('drug_allergen');
        Schema::dropIfExists('drug_branch');
        Schema::dropIfExists('drugs');
        Schema::dropIfExists('frequency_branch');
        Schema::dropIfExists('frequencies');
        Schema::dropIfExists('administration_routes_branch');
        Schema::dropIfExists('administration_routes');
        Schema::dropIfExists('dosage_forms_branch');
        Schema::dropIfExists('dosage_forms');
    }
};
