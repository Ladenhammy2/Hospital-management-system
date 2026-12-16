<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.9 — Qualification types: the credential categories staff records
// tag — MBBS, RN, BPharm, diplomas, certificates, licences.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qualification_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('level', 20)->nullable(); // certificate|diploma|degree|masters|doctorate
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
        Schema::create('qualification_type_branch', function (Blueprint $table) {
            $table->foreignId('qualification_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['qualification_type_id', 'branch_id'], 'qual_type_branch_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qualification_type_branch');
        Schema::dropIfExists('qualification_types');
    }
};
