<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A2.2 — Clinic / sub-department master: the bookable unit under a
// department that appointments schedule into.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_bookable')->default(true); // false = grouping sub-department
            $table->string('location')->nullable();
            $table->string('phone_extension', 20)->nullable();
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
        Schema::create('clinic_branch', function (Blueprint $table) {
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['clinic_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_branch');
        Schema::dropIfExists('clinics');
    }
};
