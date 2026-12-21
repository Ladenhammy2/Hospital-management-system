<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** B6.8 alert rollup — one OPEN alert per (order item, analyte):
 *  a re-firing critical on a later result version updates the open
 *  row's snapshot in place and counts the recurrence instead of
 *  queueing a twin. `lab_test_parameter_id` is the real dedupe key
 *  (the parameter_name snapshot could drift if the master renames);
 *  `occurrences` keeps the repeat visible in the queue. Acknowledged
 *  alerts are unaffected — a critical that recurs after an ack opens
 *  a fresh row, so every episode still demands its own note (C-4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_critical_alerts', function (Blueprint $table) {
            $table->foreignId('lab_test_parameter_id')->nullable()->after('lab_order_item_id')
                ->constrained('lab_test_parameters')->nullOnDelete();
            $table->unsignedSmallInteger('occurrences')->default(1)->after('flag');
            $table->index(['lab_order_item_id', 'lab_test_parameter_id', 'acknowledged_at'], 'lca_rollup_idx');
        });

        // Backfill the parameter link from the raised-against value
        // (portable form — sqlite runs this in tests, MySQL in dev).
        DB::table('lab_critical_alerts')->orderBy('id')->lazy()->each(function ($a) {
            DB::table('lab_critical_alerts')->where('id', $a->id)->update([
                'lab_test_parameter_id' => DB::table('lab_result_values')
                    ->where('id', $a->lab_result_value_id)->value('lab_test_parameter_id'),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('lab_critical_alerts', function (Blueprint $table) {
            $table->dropIndex('lca_rollup_idx');
            $table->dropConstrainedForeignId('lab_test_parameter_id');
            $table->dropColumn('occurrences');
        });
    }
};
