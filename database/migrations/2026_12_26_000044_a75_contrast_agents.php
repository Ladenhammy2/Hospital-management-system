<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A7.5 — the contrast-agent vocabulary. The safety pipeline
        // (uses_contrast flag → C-2 allergy echo → pre-perform
        // checklist gate) exists; this adds WHAT the agent IS:
        // a named registry with a class the allergy matcher binds to,
        // the study's default pick, and the administered agent + dose
        // recorded on the checklist.
        Schema::create('contrast_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('agent_type', 20);                        // iodinated | gadolinium | barium | other
            $table->string('concentration', 60)->nullable();          // e.g. "350 mgI/mL"
            $table->string('default_dose', 60)->nullable();           // e.g. "100 mL IV"
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });
        Schema::create('contrast_agent_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contrast_agent_id')->constrained('contrast_agents')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['contrast_agent_id', 'branch_id'], 'contrast_agent_branch_unique');
        });

        Schema::table('imaging_tests', function (Blueprint $table) {
            $table->foreignId('contrast_agent_id')->nullable()->after('uses_contrast')
                ->constrained('contrast_agents')->nullOnDelete();
        });
        Schema::table('imaging_contrast_checklists', function (Blueprint $table) {
            $table->foreignId('contrast_agent_id')->nullable()->after('imaging_order_item_id')
                ->constrained('contrast_agents')->nullOnDelete();
            $table->string('dose', 60)->nullable()->after('consent_obtained');
        });
    }

    public function down(): void
    {
        Schema::table('imaging_contrast_checklists', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contrast_agent_id');
            $table->dropColumn('dose');
        });
        Schema::table('imaging_tests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contrast_agent_id');
        });
        Schema::dropIfExists('contrast_agent_branch');
        Schema::dropIfExists('contrast_agents');
    }
};
