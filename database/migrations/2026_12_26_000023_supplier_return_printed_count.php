<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.11 — F-9 print tracking on the return's dispatch note:
 *  every render counts, reprints carry the COPY watermark. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_returns', function (Blueprint $table) {
            $table->unsignedInteger('printed_count')->default(0)->after('writeoff_reason');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_returns', function (Blueprint $table) {
            $table->dropColumn('printed_count');
        });
    }
};
