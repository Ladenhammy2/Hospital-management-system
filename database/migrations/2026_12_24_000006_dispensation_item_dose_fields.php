<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B8.3 — the counter-sale entry row mirrors the C-3 structured dose
 *  composer: dose/measure/freq/days/route captured at bill time so the
 *  handover label and the sold line read like a prescription line.
 *  All nullable — an unlisted free-text line may carry none. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispensation_items', function (Blueprint $table) {
            $table->decimal('dose_amount', 10, 2)->nullable()->after('other_drug');
            $table->string('dose_unit', 15)->nullable()->after('dose_amount');
            $table->foreignId('frequency_id')->nullable()->after('dose_unit')->constrained('frequencies')->nullOnDelete();
            $table->unsignedSmallInteger('duration_days')->nullable()->after('frequency_id');
            $table->foreignId('route_id')->nullable()->after('quantity_unit')->constrained('administration_routes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dispensation_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('frequency_id');
            $table->dropConstrainedForeignId('route_id');
            $table->dropColumn(['dose_amount', 'dose_unit', 'duration_days']);
        });
    }
};
