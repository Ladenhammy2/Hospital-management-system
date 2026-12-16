<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // B1.9 — category change history. A history row is written for
        // every change attempt: 'applied' immediately, or 'pending' when
        // the target category's requires_approval flag demands sign-off
        // (approved/rejected later by a B1.9.approve holder). Rows are
        // append-only history — no update/delete paths exist.
        Schema::create('patient_category_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();

            $table->foreignId('from_category_id')->nullable()->constrained('patient_categories')->nullOnDelete();
            $table->foreignId('to_category_id')->nullable()->constrained('patient_categories')->nullOnDelete();
            $table->string('reason', 500);
            $table->string('status', 20); // applied | pending | rejected

            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_category_changes');
    }
};
