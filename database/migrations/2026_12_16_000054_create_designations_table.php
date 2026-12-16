<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.2 — Designation master: job titles (Doctor, Nurse, Receptionist)
// that classify staff; is_clinical marks provider-eligible roles.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('category', 30); // medical | nursing | allied_health | administrative | support
            $table->string('seniority', 20)->nullable(); // entry | junior | mid | senior | lead | consultant
            $table->boolean('is_clinical')->default(false); // may hold a doctor profile (A3.4)
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        // Facility scope: empty = available in every facility.
        Schema::create('designation_branch', function (Blueprint $table) {
            $table->foreignId('designation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['designation_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('designation_branch');
        Schema::dropIfExists('designations');
    }
};
