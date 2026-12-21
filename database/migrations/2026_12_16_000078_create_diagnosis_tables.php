<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.4 — diagnosis entry. Two shapes:
 *   diagnosis_codes — A5.5 ICD catalogue (master shape + facility
 *     pivot + `notifiable` — the C-7 surveillance flag).
 *   diagnoses — the encounter's working list: catalogue code OR
 *     free-text escape, type (primary/provisional/differential),
 *     rank, notes, active → withdrawn (D-7, never deleted). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diagnosis_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);                 // ICD-10 — 'J06.9'
            $table->string('name', 200);
            $table->string('description', 1000)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->boolean('notifiable')->default(false); // C-7 surveillance flag
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('diagnosis_code_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('diagnosis_code_id')->constrained('diagnosis_codes')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['diagnosis_code_id', 'branch_id']);
        });

        Schema::create('diagnoses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('encounter_id')->constrained('encounters');
            $table->foreignId('diagnosis_code_id')->nullable()->constrained('diagnosis_codes')->nullOnDelete();
            $table->string('other_diagnosis', 200)->nullable(); // free-text escape — code OR this, one required
            $table->string('type', 15)->default('provisional'); // primary | provisional | differential
            $table->unsignedSmallInteger('rank')->default(0);
            $table->string('notes', 1000)->nullable();
            $table->boolean('notifiable')->default(false); // stamped from the code — C-7
            $table->string('status', 10)->default('active');    // active | withdrawn
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdrawn_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['encounter_id', 'status']);
            $table->index(['branch_id', 'notifiable']); // the surveillance feed reads this
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diagnoses');
        Schema::dropIfExists('diagnosis_code_branch');
        Schema::dropIfExists('diagnosis_codes');
    }
};
