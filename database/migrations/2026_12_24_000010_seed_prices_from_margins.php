<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Backfill A8.24 price rows for the seeded catalogue — every drug
 * carrying a cost and owning no generic price row gets an approved
 * row at cost × (1 + effective margin), so seeded products are
 * chargeable out of the box instead of resolving 0/unresolved.
 * Margin precedence mirrors the pricing engine: the drug's own
 * margin_percent, then the finance.default_margin_percent setting.
 * Baseline rows are system-authored (no creator/approver) — M-6
 * governs user-posted prices, not the seed. Idempotent by the
 * exists-check, same as the ClinicalCatalogueSeeder path.
 */
return new class extends Migration
{
    public function up(): void
    {
        $raw = \App\Models\Setting::query()
            ->where('key', 'finance.default_margin_percent')
            ->whereNull('company_id')->value('value');
        $default = ($raw === null || $raw === '') ? null : (float) $raw;

        \App\Models\Drug::withoutGlobalScopes()
            ->whereNotNull('cost_price')
            ->orderBy('id')
            ->chunkById(200, function ($drugs) use ($default) {
                foreach ($drugs as $drug) {
                    $margin = $drug->margin_percent !== null ? (float) $drug->margin_percent : $default;
                    if ($margin === null) {
                        continue;
                    }

                    $priced = \App\Models\DrugPrice::withoutGlobalScopes()
                        ->where('drug_id', $drug->id)
                        ->whereNull('patient_category_id')
                        ->exists();
                    if ($priced) {
                        continue;
                    }

                    \App\Models\DrugPrice::forceCreate([
                        'company_id' => $drug->company_id,
                        'drug_id' => $drug->id,
                        'patient_category_id' => null,
                        'price' => round((float) $drug->cost_price * (1 + $margin / 100), 2),
                        'effective_from' => now()->toDateString(),
                        'status' => 'approved',
                        'approved_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Removes only the system-authored rows this seed produced —
        // user-posted prices always carry created_by.
        \App\Models\DrugPrice::withoutGlobalScopes()
            ->where('status', 'approved')
            ->whereNull('created_by')->whereNull('approved_by')
            ->delete();
    }
};
