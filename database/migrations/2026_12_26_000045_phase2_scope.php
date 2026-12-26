<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** §3.2 phase-2 — the lab-section scoping pivot, same shape as
 *  imaging_modality_user (S-9) and store_user (I-9): once any row
 *  exists for the company, lab bench verbs (collect / receive /
 *  enter / verify / amend) act only on the actor's assigned
 *  sections. Unconfigured = unrestricted; is_system roles are
 *  wider scope by design. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_section_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lab_section_id')->constrained('lab_sections')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'lab_section_id'], 'lsu_user_section_unique');
            $table->index('lab_section_id', 'lsu_section_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_section_user');
    }
};
