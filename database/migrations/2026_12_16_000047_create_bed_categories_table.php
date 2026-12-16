<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A2.6 — Bed category / ward type master: the tariff band a bed or
// ward bills at (general / private / ICU …). D-3 inpatient reserve.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bed_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('daily_rate', 12, 2)->nullable(); // default bed-day tariff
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
        Schema::create('bed_category_branch', function (Blueprint $table) {
            $table->foreignId('bed_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['bed_category_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bed_category_branch');
        Schema::dropIfExists('bed_categories');
    }
};
