<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** B9.12 — a claim covers the patient's whole sponsor-billed set, not
 *  one invoice. The link inverts: `invoices.insurance_claim_id` puts
 *  each bill on AT MOST one claim (the old unique-invoice invariant,
 *  kept), and `insurance_claims.patient_id` carries the member on the
 *  header. Existing 1:1 claims backfill onto the new column before
 *  `insurance_claims.invoice_id` retires. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('insurance_claim_id')->nullable()->after('patient_sponsor_id')
                ->constrained('insurance_claims')->nullOnDelete();
            $table->index('insurance_claim_id', 'inv_claim_idx');
        });
        Schema::table('insurance_claims', function (Blueprint $table) {
            $table->foreignId('patient_id')->nullable()->after('invoice_id')
                ->constrained('patients')->nullOnDelete();
        });

        // Backfill: existing claims hang off invoice_id — point the
        // invoice at its claim and carry the member onto the header.
        DB::table('insurance_claims')->whereNotNull('invoice_id')->orderBy('id')
            ->get()->each(function ($claim) {
                $patientId = DB::table('invoices')->where('id', $claim->invoice_id)
                    ->value('patient_id');
                DB::table('invoices')->where('id', $claim->invoice_id)
                    ->update(['insurance_claim_id' => $claim->id]);
                DB::table('insurance_claims')->where('id', $claim->id)
                    ->update(['patient_id' => $patientId]);
            });

        Schema::table('insurance_claims', function (Blueprint $table) {
            $table->dropForeign(['invoice_id']);
            $table->dropUnique('claim_invoice_unique');
            $table->dropColumn('invoice_id');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_claims', function (Blueprint $table) {
            $table->foreignId('invoice_id')->nullable()->after('claim_number')
                ->constrained('invoices')->cascadeOnDelete();
        });
        DB::table('invoices')->whereNotNull('insurance_claim_id')->orderBy('id')
            ->get()->each(function ($inv) {
                DB::table('insurance_claims')->where('id', $inv->insurance_claim_id)
                    ->update(['invoice_id' => $inv->id]);
            });
        Schema::table('insurance_claims', function (Blueprint $table) {
            $table->dropConstrainedForeignId('patient_id');
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('inv_claim_idx');
            $table->dropConstrainedForeignId('insurance_claim_id');
        });
    }
};
