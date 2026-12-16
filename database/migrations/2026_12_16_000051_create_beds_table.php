<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A2.5 — Bed master: individual beds under a ward. Status is reserved
// now (D-3) — occupancy workflows arrive with IPD.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('beds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30); // bed number / label
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('ward_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bed_category_id')->nullable()->constrained()->nullOnDelete(); // overrides ward default
            $table->string('status', 20)->default('available'); // available, occupied, maintenance, reserved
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
        Schema::create('bed_branch', function (Blueprint $table) {
            $table->foreignId('bed_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['bed_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bed_branch');
        Schema::dropIfExists('beds');
    }
};
