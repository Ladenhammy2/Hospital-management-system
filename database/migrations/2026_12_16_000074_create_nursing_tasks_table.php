<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.5 — the nursing task list: the nurse's to-do board across
 *  live visits. Each task hangs off a visit (who it's for), carries
 *  an optional due time, and runs pending → done | skipped with a
 *  completion note (what happened / why it was skipped).
 *
 *  Today tasks are nurse-created on the board; later blocks (B5
 *  orders, B6 pharmacy) will auto-seed them — e.g. a doctor's
 *  injection order lands here as pending work. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nursing_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('visit_id')->constrained('visits');
            $table->string('task', 300);
            $table->timestamp('due_at')->nullable();
            $table->string('status', 10)->default('pending'); // pending | done | skipped
            $table->string('completion_note', 500)->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('done_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['visit_id', 'status']);
            $table->index(['branch_id', 'status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nursing_tasks');
    }
};
