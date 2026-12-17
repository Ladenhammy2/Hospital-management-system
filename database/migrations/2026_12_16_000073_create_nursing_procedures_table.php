<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.4 — treatment-room register: injections, dressings and small
 *  procedures done at the nursing station during a visit.
 *
 *  One table, `kind` discriminates the record shape:
 *  - injection → drug + dose + route + site (the medication given)
 *  - dressing  → site + description (wound/dressing detail)
 *  - procedure → procedure_name + description (e.g. nebulization)
 *
 *  `outcome` records how it went; done_by/done_at stamp the act.
 *  Append-only like vitals and notes — corrections are new entries. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nursing_procedures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('visit_id')->constrained('visits');
            $table->string('kind', 15);              // injection | dressing | procedure
            $table->string('drug', 150)->nullable();
            $table->string('dose', 100)->nullable();
            $table->string('route', 10)->nullable(); // IM | IV | SC | ID | other
            $table->string('site', 100)->nullable();
            $table->string('procedure_name', 150)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('outcome', 500)->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('done_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['visit_id', 'done_at']);
            $table->index(['branch_id', 'done_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nursing_procedures');
    }
};
