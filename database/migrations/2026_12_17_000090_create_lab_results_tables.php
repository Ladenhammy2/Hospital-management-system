<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B6 phase 2 — the result engine.
 *
 *  `lab_results` — one result per order line, versioned (C-5): the
 *  live row runs preliminary → final → amended (superseded); a
 *  correction is a NEW row (version+1, amends_id → the row it
 *  corrects, amendment_reason mandatory). Entry/validation/release
 *  are three separate stamps — entered ≠ validated is enforced in
 *  the service (SoD); released_at is the C-6 gate: the chart and the
 *  print only ever see released versions.
 *
 *  `lab_result_values` — one row per parameter on a result: the
 *  typed value, its unit snapshot, the C-4 flag resolved at entry
 *  time, and `ref_range_used` — the D-8 snapshot of the range text
 *  that flagged it, so editing the band later never rewrites a
 *  printed report.
 *
 *  `lab_critical_alerts` — a critical flag raises a row automatically
 *  (C-4: cannot be silently dismissed); it stays open until someone
 *  acknowledges it with a note (B6.8). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('lab_order_item_id')->constrained('lab_order_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('amends_id')->nullable()->constrained('lab_results')->nullOnDelete();
            $table->string('amendment_reason', 300)->nullable();
            $table->string('status', 12)->default('preliminary');   // preliminary → final → amended
            $table->foreignId('entered_by')->constrained('users');
            $table->timestamp('entered_at');
            $table->foreignId('validated_by')->nullable()->constrained('users');
            $table->timestamp('validated_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users');
            $table->timestamp('released_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['lab_order_item_id', 'version'], 'lab_results_item_version');
            $table->index(['branch_id', 'status', 'entered_at'], 'lab_results_bench');
        });

        Schema::create('lab_result_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('lab_result_id')->constrained('lab_results')->cascadeOnDelete();
            $table->foreignId('lab_test_parameter_id')->constrained('lab_test_parameters');
            $table->text('value')->nullable();
            $table->decimal('value_numeric', 14, 4)->nullable();
            $table->string('unit_name', 60)->nullable();
            $table->string('flag', 14)->default('normal');   // normal|low|high|critical_low|critical_high
            $table->string('ref_range_used', 120)->nullable();
            $table->timestamps();

            $table->unique(['lab_result_id', 'lab_test_parameter_id'], 'lab_result_values_unique');
            $table->index(['lab_test_parameter_id', 'flag'], 'lab_result_values_flag');
        });

        Schema::create('lab_critical_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('lab_result_value_id')->constrained('lab_result_values')->cascadeOnDelete();
            $table->foreignId('lab_order_item_id')->constrained('lab_order_items')->cascadeOnDelete();
            $table->timestamp('raised_at');
            $table->foreignId('acknowledged_by')->nullable()->constrained('users');
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('ack_note', 300)->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'acknowledged_at'], 'lab_critical_alerts_open');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_critical_alerts');
        Schema::dropIfExists('lab_result_values');
        Schema::dropIfExists('lab_results');
    }
};
