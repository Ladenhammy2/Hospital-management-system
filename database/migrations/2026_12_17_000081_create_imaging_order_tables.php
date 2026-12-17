<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.8 — imaging order entry.
 *   A7.1 imaging_modalities — X-ray/US/CT/MRI… `ionizing` drives the
 *                             pregnancy flag (radiation + pregnancy is
 *                             the classic imaging contraindication).
 *   A7.3 body_regions       — chest/abdomen/spine… items can add a side.
 *   A7.2 imaging_tests      — the procedure catalogue: modality + region
 *                             + uses_contrast (iodinated → allergy flag)
 *                             + duration + price (F-3's charge seed).
 *   imaging_orders          — the requisition on the encounter (D-2):
 *                             ordering clinician + time (C-9), priority,
 *                             clinical note; ordered | cancelled.
 *   imaging_order_items     — one study per line: ordered → scheduled →
 *                             performed → reported → approved |
 *                             cancelled (B7 owns the middle), `side`
 *                             (left/right/bilateral), the stamped safety
 *                             flags (contrast_flag, pregnancy_flag). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imaging_modalities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->boolean('ionizing')->default(false);            // X-ray/CT/fluoro/mammo → pregnancy flag
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('imaging_modality_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_modality_id')->constrained('imaging_modalities')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['imaging_modality_id', 'branch_id'], 'imaging_modality_branch_unique');
        });

        Schema::create('body_regions', function (Blueprint $table) {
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

        Schema::create('body_region_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('body_region_id')->constrained('body_regions')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['body_region_id', 'branch_id']);
        });

        // A7.2 — the procedure catalogue.
        Schema::create('imaging_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->foreignId('imaging_modality_id')->nullable()->constrained('imaging_modalities')->nullOnDelete();
            $table->foreignId('body_region_id')->nullable()->constrained('body_regions')->nullOnDelete();
            $table->boolean('uses_contrast')->default(false);        // iodinated → contrast-allergy flag
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'name']);
        });

        Schema::create('imaging_test_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_test_id')->constrained('imaging_tests')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['imaging_test_id', 'branch_id']);
        });

        Schema::create('imaging_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('encounter_id')->constrained('encounters');
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete(); // C-9
            $table->timestamp('ordered_at');
            $table->string('status', 12)->default('ordered');       // ordered | cancelled
            $table->string('priority', 8)->default('routine');
            $table->string('clinical_note', 500)->nullable();       // the radiologist's protocol input
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['encounter_id', 'status']);
            $table->index(['branch_id', 'status', 'ordered_at']);   // B7.1 worklist's index
        });

        Schema::create('imaging_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('imaging_order_id')->constrained('imaging_orders');
            $table->foreignId('imaging_test_id')->nullable()->constrained('imaging_tests')->nullOnDelete();
            $table->string('side', 10)->nullable();                 // left | right | bilateral
            $table->string('status', 12)->default('ordered');       // ordered→scheduled→performed→reported→approved | cancelled
            $table->boolean('contrast_flag')->default(false);       // C-2 echo: iodinated + contrast allergy
            $table->boolean('pregnancy_flag')->default(false);      // ionizing + pregnant patient
            $table->foreignId('diagnosis_id')->nullable()->constrained('diagnoses')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['imaging_order_id', 'imaging_test_id', 'side'], 'imaging_item_unique');
            $table->index(['status', 'imaging_test_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imaging_order_items');
        Schema::dropIfExists('imaging_orders');
        Schema::dropIfExists('imaging_test_branch');
        Schema::dropIfExists('imaging_tests');
        Schema::dropIfExists('body_region_branch');
        Schema::dropIfExists('body_regions');
        Schema::dropIfExists('imaging_modality_branch');
        Schema::dropIfExists('imaging_modalities');
    }
};
