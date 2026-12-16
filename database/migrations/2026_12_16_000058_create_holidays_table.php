<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.8 — Holidays calendar: company holidays by date. Schedules and
// appointments consult these before offering slots. recurs_yearly
// marks fixed dates that repeat (e.g. Christmas Day).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->date('date'); // the day the holiday falls on
            $table->boolean('recurs_yearly')->default(false); // repeats every year
            $table->string('colour', 10)->nullable(); // calendar marker — TAG_COLOURS palette
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'date']);
        });

        // Facility scope: empty = applies to every facility.
        Schema::create('holiday_branch', function (Blueprint $table) {
            $table->foreignId('holiday_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['holiday_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_branch');
        Schema::dropIfExists('holidays');
    }
};
