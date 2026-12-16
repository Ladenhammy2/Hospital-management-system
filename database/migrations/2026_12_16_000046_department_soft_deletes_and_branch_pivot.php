<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A2.1 — Departments ride the shared master shape: soft deletes (D-7)
// and a facility pivot (empty = operates in every facility).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::create('department_branch', function (Blueprint $table) {
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['department_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('department_branch');
        Schema::table('departments', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
