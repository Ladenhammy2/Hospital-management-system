<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.1 — Staff/employee master: the register doctor profiles (A3.4),
// schedules (A3.5) and rostering hang off. Code unique per company;
// name deliberately NOT unique (two staff can share a name).
// Also activates departments.head_staff_id (deferred since 000010).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30); // staff/payroll number
            $table->string('name', 150); // full name — not unique
            $table->text('description')->nullable(); // notes
            $table->foreignId('designation_id')->constrained('designations')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('gender_id')->nullable()->constrained('genders')->nullOnDelete();
            $table->string('employment_type', 20); // permanent | contract | locum | intern | volunteer
            $table->string('employment_status', 20)->default('active'); // active | on_leave | suspended | exited
            $table->date('date_joined')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('id_number', 30)->nullable(); // national ID / passport
            $table->string('license_no', 50)->nullable(); // professional licence
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'id_number']);
            $table->index(['company_id', 'department_id']);
        });

        // Facility scope: empty = works across every facility.
        Schema::create('staff_branch', function (Blueprint $table) {
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['staff_id', 'branch_id']);
        });

        // Deferred FK from the departments table (A2.1) — now resolvable.
        Schema::table('departments', function (Blueprint $table) {
            $table->foreign('head_staff_id')->references('id')->on('staff')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropForeign(['head_staff_id']);
        });
        Schema::dropIfExists('staff_branch');
        Schema::dropIfExists('staff');
    }
};
