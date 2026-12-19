<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B9.3 — payment collection columns on `payments`:
 *
 *   reference      External transaction reference — mobile-money code,
 *                  card auth, bank slip no. Optional for cash.
 *   client_ref     Idempotency key supplied by the client (V-8): a
 *                  replayed collect request returns the ORIGINAL
 *                  payment instead of double-posting. Unique per
 *                  invoice; NULLs exempt (keyless posts stay legal).
 *   printed_count  F-9 — every receipt print is counted; reprints
 *                  render a COPY watermark.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('reference', 60)->nullable()->after('method');
            $table->string('client_ref', 64)->nullable()->after('reference');
            $table->unsignedSmallInteger('printed_count')->default(0)->after('reversed_reason');
            $table->unique(['invoice_id', 'client_ref'], 'pay_invoice_clientref_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('pay_invoice_clientref_unique');
            $table->dropColumn(['reference', 'client_ref', 'printed_count']);
        });
    }
};
