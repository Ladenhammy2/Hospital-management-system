<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.3 — the consultation SOAP note: the doctor's clinical record on
 *  the encounter (D-2). draft → final on sign-off; C-5 makes final
 *  immutable — corrections are addenda rows that preserve the
 *  original and carry their own author/timestamp. Record ownership:
 *  a draft is editable only by its author. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consultation_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('encounter_id')->constrained('encounters');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('chief_complaint');          // S — the story
            $table->text('examination')->nullable();  // O — findings
            $table->text('assessment')->nullable();   // A — impression
            $table->text('plan')->nullable();         // P — the plan
            $table->string('status', 10)->default('draft'); // draft | final
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['encounter_id', 'status']);
        });

        Schema::create('consultation_note_addenda', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('consultation_note_id')->constrained('consultation_notes');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('consultation_note_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultation_note_addenda');
        Schema::dropIfExists('consultation_notes');
    }
};
