<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A8 items 5–7:
 *   drug_interactions     — A8.15: generic × generic pairs with a
 *                           severity; keying on the generic means every
 *                           brand inherits the rule (needs A8.4 links).
 *   drug_contraindications — A8.16: generic × condition pattern (name
 *                           substring and/or ICD code prefix).
 *   prescription_items    — the C-2 stamps for both scans: flag +
 *                           note snapshot ("warfarin × aspirin").
 *   store_drug_levels     — A8.20: per-store min/max; the store row
 *                           overrides the drug's global reorder_level.
 *   stock_bins            — A8.21: named shelf/put-away locations under
 *                           a store; batches carry a nullable bin_id. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drug_interactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            // Canonical pair — a_id < b_id enforced at write.
            $t->foreignId('generic_a_id')->constrained('generic_names')->cascadeOnDelete();
            $t->foreignId('generic_b_id')->constrained('generic_names')->cascadeOnDelete();
            // major | moderate demand an override; minor is a soft note.
            $t->string('severity', 10)->default('moderate');
            $t->string('description', 300)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['company_id', 'generic_a_id', 'generic_b_id'], 'di_pair_unique');
        });

        Schema::create('drug_contraindications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('generic_name_id')->constrained('generic_names')->cascadeOnDelete();
            // Match on patient_conditions: `condition` is a substring of
            // the condition name, `code` an ICD prefix. At least one.
            $t->string('condition', 100)->nullable();
            $t->string('code', 20)->nullable();
            $t->string('severity', 10)->default('moderate');
            $t->string('warning', 300)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::table('prescription_items', function (Blueprint $t) {
            // C-2 stamps — set at add, re-scanned at sign (co-items and
            // conditions can change between the two).
            $t->boolean('interaction_flag')->default(false)->after('unchecked');
            $t->string('interaction_note', 300)->nullable()->after('interaction_flag');
            $t->boolean('contraindication_flag')->default(false)->after('interaction_note');
            $t->string('contraindication_note', 300)->nullable()->after('contraindication_flag');
        });

        Schema::create('store_drug_levels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $t->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $t->decimal('min_level', 12, 3)->nullable(); // below → LOW badge
            $t->decimal('max_level', 12, 3)->nullable(); // above → OVER badge
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['store_id', 'drug_id']);
        });

        Schema::create('stock_bins', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->string('description', 300)->nullable();
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();

            $t->unique(['store_id', 'code']);
        });

        Schema::table('pharmacy_batches', function (Blueprint $t) {
            $t->foreignId('bin_id')->nullable()->after('supplier_id')
                ->constrained('stock_bins')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pharmacy_batches', fn (Blueprint $t) => $t->dropConstrainedForeignId('bin_id'));
        Schema::dropIfExists('stock_bins');
        Schema::dropIfExists('store_drug_levels');
        Schema::table('prescription_items', fn (Blueprint $t) => $t->dropColumn([
            'interaction_flag', 'interaction_note', 'contraindication_flag', 'contraindication_note',
        ]));
        Schema::dropIfExists('drug_contraindications');
        Schema::dropIfExists('drug_interactions');
    }
};
