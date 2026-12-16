<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A2.3 — Ward / unit master: inpatient units holding beds. Optional
// department link and default bed category (tariff class). D-3 reserve.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('bed_category_id')->nullable()->constrained()->nullOnDelete();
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
        Schema::create('ward_branch', function (Blueprint $table) {
            $table->foreignId('ward_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['ward_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ward_branch');
        Schema::dropIfExists('wards');
    }
};
