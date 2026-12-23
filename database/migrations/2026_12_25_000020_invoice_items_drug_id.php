<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.10↔B9 — usage reconciliation needs to know WHICH drug a
 *  consumable charge line billed (lines key `source_id` to the order
 *  item, shared across a package). `drug_id` is a plain snapshot
 *  reference like `source_id` — unconstrained so a financial line
 *  never couples to the catalogue's lifecycle; set on
 *  `procedure_order_item_consumable` rows only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->unsignedBigInteger('drug_id')->nullable()->after('source_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropIndex(['drug_id']);
            $table->dropColumn('drug_id');
        });
    }
};
