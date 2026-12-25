<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A8.12 — units of measure for pharmacy. The existing
 *  `units_of_measure` master (A6.6, lab-side) is the shared
 *  vocabulary; `drugs.base_uom_id` names the drug's stock-keeping
 *  unit and `drug_uom_conversions` maps pack/outer units onto it
 *  (1 box = 30 tabs) for stock math. DOSE_UNITS/QUANTITY_UNITS stay
 *  code enums — the Rx-time clinical vocabularies (see HMS_RULES). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->foreignId('base_uom_id')->nullable()->after('storage_condition_id')
                ->constrained('units_of_measure')->nullOnDelete();
        });

        Schema::create('drug_uom_conversions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            // 1 `uom_id` = `factor` × the drug's base unit.
            $t->foreignId('uom_id')->constrained('units_of_measure')->cascadeOnDelete();
            $t->decimal('factor', 12, 4);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['drug_id', 'uom_id'], 'duc_drug_uom_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drug_uom_conversions');
        Schema::table('drugs', function (Blueprint $t) {
            $t->dropConstrainedForeignId('base_uom_id');
        });
    }
};
