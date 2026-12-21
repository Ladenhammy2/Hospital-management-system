<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Product profit margins — the A8.24 price suggestion engine.
 *  `drugs.margin_percent`       — per-product markup policy.
 *  `patient_categories.margin_percent` — per-payer-tier markup; wins
 *  over the product margin when the price row is category-scoped.
 *  Both stay nullable: a blank margin falls through to the company
 *  default (finance.default_margin_percent setting). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drugs', function (Blueprint $table) {
            $table->decimal('margin_percent', 7, 2)->nullable()->after('cost_price');
        });
        Schema::table('patient_categories', function (Blueprint $table) {
            $table->decimal('margin_percent', 7, 2)->nullable()->after('default_discount_pct');
        });
    }

    public function down(): void
    {
        Schema::table('drugs', function (Blueprint $table) {
            $table->dropColumn('margin_percent');
        });
        Schema::table('patient_categories', function (Blueprint $table) {
            $table->dropColumn('margin_percent');
        });
    }
};
