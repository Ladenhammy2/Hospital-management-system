<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A3.6 — Shift definition master: named time templates (Morning
// 08–14, Night 22–06) reused by doctor schedules and rosters.
// end <= start means the shift crosses midnight (derived, not stored).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('break_minutes')->default(0); // unpaid break deducted
            $table->string('colour', 10)->nullable(); // roster badge — TAG_COLOURS palette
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
        Schema::create('shift_definition_branch', function (Blueprint $table) {
            $table->foreignId('shift_definition_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['shift_definition_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_definition_branch');
        Schema::dropIfExists('shift_definitions');
    }
};
