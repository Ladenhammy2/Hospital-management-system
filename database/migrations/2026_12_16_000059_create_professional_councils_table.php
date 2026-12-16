<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.10 — Professional councils / registration bodies: the licensing
// authorities (medical council, nursing council, pharmacy board…)
// doctor profiles cite for their registration number.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('professional_councils', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('profession', 30)->nullable(); // medical | nursing | pharmacy | allied_health | dental | other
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
        Schema::create('professional_council_branch', function (Blueprint $table) {
            $table->foreignId('professional_council_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['professional_council_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('professional_council_branch');
        Schema::dropIfExists('professional_councils');
    }
};
