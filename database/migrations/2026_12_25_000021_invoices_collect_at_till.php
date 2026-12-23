<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B9.12 — a patient with current sponsor coverage never reaches the
 *  till: the cashier worklist skips their patient-papered bills from
 *  the moment they post — not only after sponsor papering. The one
 *  way a covered bill lands at the cashier is billing deliberately
 *  releasing it ("Return to patient" — assignPayer sets this flag);
 *  re-papering to a sponsor clears it again. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('collect_at_till')->default(false)->after('patient_sponsor_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('collect_at_till'));
    }
};
