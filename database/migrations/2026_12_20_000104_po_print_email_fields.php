<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B10.2 print/email — F-9 print counting (reprints render COPY) and
 *  last-send stamps for the supplier email (the audit log keeps the
 *  full per-send history, U-2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('printed_count')->default(0)->after('note');
            $table->string('emailed_to')->nullable()->after('printed_count');
            $table->timestamp('emailed_at')->nullable()->after('emailed_to');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn(['printed_count', 'emailed_to', 'emailed_at']);
        });
    }
};
