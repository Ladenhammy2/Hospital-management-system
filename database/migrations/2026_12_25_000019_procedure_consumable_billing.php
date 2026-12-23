<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.10↔B9 — the procedure package: kit consumables can bill with
 *  the procedure at order time. `billable` opts a line out (the
 *  supply still deducts from stock — it's absorbed in the procedure
 *  price); billable lines post invoice rows at the drug's resolved
 *  price × `default_qty`, and a withdrawn line credits them with the
 *  procedure charge (F-3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procedure_consumables', function (Blueprint $table) {
            $table->boolean('billable')->default(true)->after('required');
        });
    }

    public function down(): void
    {
        Schema::table('procedure_consumables', fn (Blueprint $table) => $table->dropColumn('billable'));
    }
};
