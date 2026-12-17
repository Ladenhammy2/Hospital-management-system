<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B6 phase 0 — the result-side masters the lab pipeline records
 *  against, all on the shared master shape (company scope + branch
 *  pivot + display_order + active + soft delete):
 *   A6.6  units_of_measure      — g/dL, mmol/L, x10^9/L… the parameter's
 *                                 unit + the value's display suffix.
 *   A6.8  specimen_containers   — tube types; colour rides the
 *                                 collection label (C-1's draw sanity).
 *   A6.9  collection_methods    — venipuncture, finger-prick, midstream…
 *   A6.16 rejection_reasons     — B6.4's required vocabulary.
 *   A6.4  lab_test_parameters   — the analyte dictionary (Hb, WBC,
 *                                 glucose…): unit + value_type + options.
 *   lab_test_parameter_map      — test ↔ parameter link, in grid order;
 *                                 a test's result form is its mapped rows.
 *   A6.5  lab_reference_ranges  — C-4's flagging rules per parameter ×
 *                                 (test override) × sex × age band; the
 *                                 critical_low/high columns are A6.17's
 *                                 definitions — one range row is one
 *                                 complete flagging rule.
 *   lab_tests += restricted     — S-8's restricted-class reservation
 *                                 (stored now; enforcement lands with
 *                                 the restricted-classes phase) and
 *                                 default_container_id for the label. */
return new class extends Migration
{
    public function up(): void
    {
        // Zero-extra masters — identical shape, distinct vocabularies.
        foreach ([
            ['units_of_measure', 'unit_of_measure'],
            ['collection_methods', 'collection_method'],
            ['rejection_reasons', 'rejection_reason'],
        ] as [$t, $singular]) {
            Schema::create($t, function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies');
                $table->string('code', 30);
                $table->string('name', 100);
                $table->string('description', 1000)->nullable();
                $table->unsignedSmallInteger('display_order')->nullable();
                $table->boolean('active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['company_id', 'code']);
                $table->unique(['company_id', 'name']);
            });

            Schema::create($singular.'_branch', function (Blueprint $table) use ($t, $singular) {
                $table->id();
                $table->foreignId("{$singular}_id")->constrained($t)->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(["{$singular}_id", 'branch_id'], "{$singular}_branch_unique");
            });
        }

        // A6.8 — containers carry tube colour for the label.
        Schema::create('specimen_containers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('colour', 30)->nullable();
            $table->string('description', 1000)->nullable();
            $table->unsignedSmallInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('specimen_container_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('specimen_container_id')->constrained('specimen_containers')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['specimen_container_id', 'branch_id'], 'specimen_container_branch_unique');
        });

        // A6.4 — the analyte dictionary. `value_type` drives the result
        // grid's input; `options` carries a select parameter's choices
        // (semicolon list, e.g. "Negative;Positive").
        Schema::create('lab_test_parameters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->foreignId('unit_of_measure_id')->nullable()->constrained('units_of_measure')->nullOnDelete();
            $table->string('value_type', 12)->default('numeric');   // numeric | text | select
            $table->string('options', 500)->nullable();
            $table->unsignedSmallInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('lab_test_parameter_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_test_parameter_id')->constrained('lab_test_parameters')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['lab_test_parameter_id', 'branch_id'], 'lab_test_parameter_branch_unique');
        });

        // Test ↔ parameter link — display_order preserves the result
        // grid's row order per test.
        Schema::create('lab_test_parameter_map', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_test_id')->constrained('lab_tests')->cascadeOnDelete();
            $table->foreignId('lab_test_parameter_id')->constrained('lab_test_parameters')->cascadeOnDelete();
            $table->unsignedSmallInteger('display_order')->nullable();
            $table->timestamps();

            $table->unique(['lab_test_id', 'lab_test_parameter_id'], 'lab_test_parameter_map_unique');
        });

        // A6.5 — flagging rules. `lab_test_id` null = the parameter's
        // default wherever it appears; a test-specific row overrides it
        // (fasting vs random glucose). sex/age bounds null = any.
        Schema::create('lab_reference_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->foreignId('lab_test_parameter_id')->constrained('lab_test_parameters')->cascadeOnDelete();
            $table->foreignId('lab_test_id')->nullable()->constrained('lab_tests')->cascadeOnDelete();
            $table->foreignId('gender_id')->nullable()->constrained('genders')->nullOnDelete();
            $table->unsignedInteger('age_min_days')->nullable();
            $table->unsignedInteger('age_max_days')->nullable();
            $table->decimal('low', 12, 4)->nullable();
            $table->decimal('high', 12, 4)->nullable();
            $table->decimal('critical_low', 12, 4)->nullable();
            $table->decimal('critical_high', 12, 4)->nullable();
            $table->string('text_range', 200)->nullable();           // qualitative display ("Negative")
            $table->unsignedSmallInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['lab_test_parameter_id', 'lab_test_id']);   // the C-4 resolver's lookup
        });

        Schema::create('lab_reference_range_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_reference_range_id')->constrained('lab_reference_ranges')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['lab_reference_range_id', 'branch_id'], 'lab_reference_range_branch_unique');
        });

        Schema::table('lab_tests', function (Blueprint $table) {
            $table->boolean('restricted')->default(false)->after('price');
            $table->foreignId('default_container_id')->nullable()->after('restricted')
                ->constrained('specimen_containers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lab_tests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_container_id');
            $table->dropColumn('restricted');
        });
        Schema::dropIfExists('lab_reference_range_branch');
        Schema::dropIfExists('lab_reference_ranges');
        Schema::dropIfExists('lab_test_parameter_map');
        Schema::dropIfExists('lab_test_parameter_branch');
        Schema::dropIfExists('lab_test_parameters');
        Schema::dropIfExists('specimen_container_branch');
        Schema::dropIfExists('specimen_containers');
        Schema::dropIfExists('rejection_reason_branch');
        Schema::dropIfExists('rejection_reasons');
        Schema::dropIfExists('collection_method_branch');
        Schema::dropIfExists('collection_methods');
        Schema::dropIfExists('unit_of_measure_branch');
        Schema::dropIfExists('units_of_measure');
    }
};
