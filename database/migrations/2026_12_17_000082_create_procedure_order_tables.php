<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.9 — procedure order entry.
 *   A5.6 procedures            — the catalogue the doctor orders
 *                                against: category, theatre flag,
 *                                consent flag (C-1's identification
 *                                chain continues to consent), duration,
 *                                price (F-3's charge seed).
 *   procedure_orders           — the requisition on the encounter
 *                                (D-2): ordering clinician + time (C-9),
 *                                priority, clinical note;
 *                                ordered | cancelled.
 *   procedure_order_items      — one procedure per line: `site` (the
 *                                anatomical spot, free-text), the
 *                                requested `anesthesia` class, status
 *                                ordered → scheduled → in_progress →
 *                                done | cancelled (the procedure room
 *                                owns the middle), dx indication link. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procedures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->string('category', 30)->nullable();             // minor_surgical | dressing | diagnostic | therapeutic | obstetric | dental | other
            $table->boolean('theatre_required')->default(false);
            $table->boolean('consent_required')->default(false);    // C-1 — consent paper follows the patient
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

        Schema::create('procedure_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procedure_id')->constrained('procedures')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['procedure_id', 'branch_id']);
        });

        Schema::create('procedure_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('encounter_id')->constrained('encounters');
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete(); // C-9
            $table->timestamp('ordered_at');
            $table->string('status', 12)->default('ordered');       // ordered | cancelled
            $table->string('priority', 8)->default('routine');
            $table->date('requested_for')->nullable();              // the day the doctor wants it done
            $table->string('clinical_note', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['encounter_id', 'status']);
            $table->index(['branch_id', 'status', 'ordered_at']);   // the procedure room's worklist index
        });

        Schema::create('procedure_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('procedure_order_id')->constrained('procedure_orders');
            $table->foreignId('procedure_id')->nullable()->constrained('procedures')->nullOnDelete();
            $table->string('site', 100)->nullable();                // "left forearm", "lower lip"…
            $table->string('anesthesia', 10)->nullable();           // none | local | regional | sedation | general
            $table->string('status', 12)->default('ordered');       // ordered→scheduled→in_progress→done | cancelled
            $table->foreignId('diagnosis_id')->nullable()->constrained('diagnoses')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['procedure_order_id', 'procedure_id', 'site'], 'procedure_item_unique');
            $table->index(['status', 'procedure_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_order_items');
        Schema::dropIfExists('procedure_orders');
        Schema::dropIfExists('procedure_branch');
        Schema::dropIfExists('procedures');
    }
};
