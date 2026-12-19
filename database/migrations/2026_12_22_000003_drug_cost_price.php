<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A8.3/B10 — the drug's reference purchase cost. It pre-fills order
 *  lines and is refreshed to the last landed cost on every priced
 *  receipt (GRN/manual) — the per-receipt truth stays on
 *  grn_items/pharmacy_batches (D-8). I-8: restricted data. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drugs', function (Blueprint $table) {
            $table->decimal('cost_price', 12, 2)->nullable()->after('strength');
        });
    }

    public function down(): void
    {
        Schema::table('drugs', function (Blueprint $table) {
            $table->dropColumn('cost_price');
        });
    }
};
