<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A6.3 — test panels: a lab_test flagged is_panel orders a
        // SET of component tests; the panel itself is never performed
        // (no parameters, no sample line of its own).
        Schema::table('lab_tests', function (Blueprint $table) {
            $table->boolean('is_panel')->default(false)->after('lab_section_id');
        });
        Schema::create('lab_test_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panel_test_id')->constrained('lab_tests')->cascadeOnDelete();
            $table->foreignId('component_test_id')->constrained('lab_tests')->cascadeOnDelete();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->timestamps();

            $table->unique(['panel_test_id', 'component_test_id'], 'lab_test_components_unique');
        });
        // Provenance: which panel expanded this item (null = picked
        // directly). Drives bundle pricing in billLabOrder.
        Schema::table('lab_order_items', function (Blueprint $table) {
            $table->foreignId('panel_test_id')->nullable()->after('lab_test_id')
                ->constrained('lab_tests')->nullOnDelete();
        });

        // A6.10 — the analyzer registry: branch-owned instruments.
        // `integration_key_id` ties a frame's credential to a known
        // machine; names on messages/QC stay as forensics but the FK
        // is the canonical link.
        Schema::create('lab_analyzers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('model', 100)->nullable();
            $table->foreignId('integration_key_id')->nullable()
                ->constrained('integration_keys')->nullOnDelete();
            $table->string('description', 300)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['branch_id', 'code']);
            $table->unique(['branch_id', 'name']);
        });
        // A6.11 — analyzer × parameter → the machine's analyte code.
        // Wins over the parameter's global `analyzer_code`.
        Schema::create('analyzer_test_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_analyzer_id')->constrained('lab_analyzers')->cascadeOnDelete();
            $table->foreignId('lab_test_parameter_id')->constrained('lab_test_parameters')->cascadeOnDelete();
            $table->string('analyte_code', 40);
            $table->foreignId('unit_of_measure_id')->nullable()
                ->constrained('units_of_measure')->nullOnDelete();
            $table->timestamps();

            $table->unique(['lab_analyzer_id', 'lab_test_parameter_id'], 'analyzer_test_map_unique');
        });
        Schema::table('lab_analyzer_messages', function (Blueprint $table) {
            $table->foreignId('analyzer_id')->nullable()->after('analyzer_name')
                ->constrained('lab_analyzers')->nullOnDelete();
        });
        Schema::table('lab_qc_records', function (Blueprint $table) {
            $table->foreignId('analyzer_id')->nullable()->after('instrument_name')
                ->constrained('lab_analyzers')->nullOnDelete();
        });

        // A6.15 — interpretation boilerplate; section-bound or generic,
        // copied into lab_results.notes (snapshot — no FK back, C-5 safe).
        Schema::create('lab_interpretation_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->foreignId('lab_section_id')->nullable()
                ->constrained('lab_sections')->nullOnDelete();
            $table->text('body');
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });
        Schema::create('lab_interpretation_template_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_interpretation_template_id')
                ->constrained('lab_interpretation_templates')->cascadeOnDelete()
                ->name('lit_branch_template_fk');
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['lab_interpretation_template_id', 'branch_id'], 'lit_branch_unique');
        });

        // A6.18 — external/referral laboratories the B6.11 send-out
        // flow targets (was a free-text `referred_to` per row).
        Schema::create('external_labs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone', 60)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });
        Schema::create('external_lab_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('external_lab_id')->constrained('external_labs')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['external_lab_id', 'branch_id'], 'ext_lab_branch_unique');
        });
        Schema::table('lab_referrals', function (Blueprint $table) {
            $table->foreignId('external_lab_id')->nullable()->after('lab_order_item_id')
                ->constrained('external_labs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lab_referrals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('external_lab_id');
        });
        Schema::dropIfExists('external_lab_branch');
        Schema::dropIfExists('external_labs');
        Schema::dropIfExists('lab_interpretation_template_branch');
        Schema::dropIfExists('lab_interpretation_templates');
        Schema::table('lab_qc_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('analyzer_id');
        });
        Schema::table('lab_analyzer_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('analyzer_id');
        });
        Schema::dropIfExists('analyzer_test_mappings');
        Schema::dropIfExists('lab_analyzers');
        Schema::table('lab_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('panel_test_id');
        });
        Schema::dropIfExists('lab_test_components');
        Schema::table('lab_tests', function (Blueprint $table) {
            $table->dropColumn('is_panel');
        });
    }
};
