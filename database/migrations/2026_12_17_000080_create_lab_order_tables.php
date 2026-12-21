<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.7 — lab order entry.
 *   A6.2 lab_sections    — hematology/biochemistry/microbiology… the
 *                          S-3 data scope for lab technologists (orders
 *                          reach them by section).
 *   A6.7 specimen_types  — blood/urine/stool/swab… the order names the
 *                          intended specimen so B6.2 knows what to draw.
 *   A6.1 lab_tests       — the catalogue: section + specimen + turnaround
 *                          + fasting flag + list price (F-3's charge seed).
 *   lab_orders           — the requisition on the encounter (D-2):
 *                          ordering clinician + reg no (C-9), priority,
 *                          clinical note; ordered → cancelled (items carry
 *                          the lab-side status machine B6 owns).
 *   lab_order_items      — one row per test: ordered → collected →
 *                          received → resulted → verified | cancelled. */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            ['lab_sections', 'lab_section'],
            ['specimen_types', 'specimen_type'],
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

            Schema::create($singular.'_branch', function (Blueprint $table) use ($t, $singular) {
                $table->id();
                $table->foreignId("{$singular}_id")->constrained($t)->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(["{$singular}_id", 'branch_id'], "{$singular}_branch_unique");
            });
        }

        // A6.1 — the test catalogue.
        Schema::create('lab_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->foreignId('lab_section_id')->nullable()->constrained('lab_sections')->nullOnDelete();
            $table->foreignId('specimen_type_id')->nullable()->constrained('specimen_types')->nullOnDelete();
            $table->unsignedSmallInteger('turnaround_hours')->nullable(); // expected result time
            $table->boolean('fasting_required')->default(false);
            $table->decimal('price', 10, 2)->nullable();                  // list price — B9's charge seed (F-3)
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'name']);
        });

        Schema::create('lab_test_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_test_id')->constrained('lab_tests')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['lab_test_id', 'branch_id']);
        });

        Schema::create('lab_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('encounter_id')->constrained('encounters');
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete(); // C-9
            $table->timestamp('ordered_at');
            $table->string('status', 12)->default('ordered');       // ordered | cancelled
            $table->string('priority', 8)->default('routine');      // routine | urgent | stat
            $table->string('clinical_note', 500)->nullable();       // indication for the lab
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['encounter_id', 'status']);
            $table->index(['branch_id', 'status', 'ordered_at']);   // B6.1 worklist's index
        });

        Schema::create('lab_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('lab_order_id')->constrained('lab_orders');
            $table->foreignId('lab_test_id')->nullable()->constrained('lab_tests')->nullOnDelete();
            $table->string('status', 12)->default('ordered');       // ordered→collected→received→resulted→verified | cancelled
            $table->foreignId('diagnosis_id')->nullable()->constrained('diagnoses')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['lab_order_id', 'lab_test_id']);
            $table->index(['status', 'lab_test_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_order_items');
        Schema::dropIfExists('lab_orders');
        Schema::dropIfExists('lab_test_branch');
        Schema::dropIfExists('lab_tests');
        Schema::dropIfExists('specimen_type_branch');
        Schema::dropIfExists('specimen_types');
        Schema::dropIfExists('lab_section_branch');
        Schema::dropIfExists('lab_sections');
    }
};
