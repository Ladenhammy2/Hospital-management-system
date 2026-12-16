<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.7 — Leave type master: annual/sick/study/maternity categories.
// Paid flag + entitlement + approval/document rules feed scheduling
// conflicts now and leave balances once HR workflows land.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_paid')->default(true);
            $table->unsignedSmallInteger('annual_entitlement_days')->nullable(); // null = untracked
            $table->unsignedSmallInteger('max_consecutive_days')->nullable(); // null = no cap
            $table->boolean('allow_carry_forward')->default(false);
            $table->boolean('requires_approval')->default(true);
            $table->boolean('requires_document')->default(false); // e.g. medical certificate
            $table->foreignId('gender_id')->nullable()->constrained('genders')->nullOnDelete(); // null = all staff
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
        Schema::create('leave_type_branch', function (Blueprint $table) {
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['leave_type_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_type_branch');
        Schema::dropIfExists('leave_types');
    }
};
