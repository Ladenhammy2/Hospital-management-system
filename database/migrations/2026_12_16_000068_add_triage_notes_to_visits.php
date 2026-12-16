<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B3.4 — the triage lane's routing note: what the nurse passes to
 *  the doctor when the visit leaves triage ("chest pain — urgent").
 *  Distinct from check_in_notes (the desk's capture at arrival);
 *  nullable so pre-lane visits stay valid. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->string('triage_notes', 500)->nullable()->after('check_in_notes');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn('triage_notes');
        });
    }
};
