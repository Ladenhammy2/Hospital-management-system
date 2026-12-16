<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.3 — Specialties & sub-specialties: a 2-level self-parenting tree
// (General Medicine → Cardiology). Doctors get booked by specialty;
// referrers and doctor profiles link here.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('specialties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('level', 20)->default('specialty'); // specialty | sub_specialty
            $table->foreignId('parent_id')->nullable()
                ->constrained('specialties')->nullOnDelete();
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'parent_id']);
        });

        // Facility scope: empty = available in every facility.
        Schema::create('specialty_branch', function (Blueprint $table) {
            $table->foreignId('specialty_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['specialty_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('specialty_branch');
        Schema::dropIfExists('specialties');
    }
};
