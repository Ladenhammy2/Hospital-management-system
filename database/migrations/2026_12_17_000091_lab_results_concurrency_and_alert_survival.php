<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B6 hardening (security scan findings 1–2):
 *
 *  `lab_results` — unique (lab_order_item_id, version): the DB-level
 *  backstop that makes two concurrent enter/amend writers collide
 *  instead of forking the C-5 version chain (V-9).
 *
 *  `lab_result_values` — soft deletes: a draft rewrite used to hard-
 *  delete values, and the critical alert's cascade FK deleted the
 *  alert with them — a silently-dismissed critical (C-4). Values now
 *  soft-delete so alerts keep their target row forever (D-7).
 *
 *  `lab_critical_alerts` — D-8 snapshot of what raised it (parameter,
 *  value, unit, flag): the alert stays meaningful even when the value
 *  row is later edited — the alert answers "what was seen" not "what
 *  is there now".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_results', function (Blueprint $table) {
            $table->unique(['lab_order_item_id', 'version'], 'lab_results_version_unique');
        });

        Schema::table('lab_result_values', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('lab_critical_alerts', function (Blueprint $table) {
            $table->string('parameter_name', 120)->nullable()->after('lab_order_item_id');
            $table->string('result_value', 120)->nullable()->after('parameter_name');
            $table->string('unit_name', 60)->nullable()->after('result_value');
            $table->string('flag', 14)->nullable()->after('unit_name');
        });

        // Backfill the snapshot on alerts raised before this change.
        \App\Models\LabCriticalAlert::query()->whereNull('parameter_name')->get()
            ->each(function ($a) {
                $v = \App\Models\LabResultValue::withTrashed()->find($a->lab_result_value_id);
                $a->update([
                    'parameter_name' => $v?->parameter?->name,
                    'result_value' => $v?->value,
                    'unit_name' => $v?->unit_name,
                    'flag' => $v?->flag,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('lab_critical_alerts', function (Blueprint $table) {
            $table->dropColumn(['parameter_name', 'result_value', 'unit_name', 'flag']);
        });
        Schema::table('lab_result_values', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
        Schema::table('lab_results', function (Blueprint $table) {
            $table->dropUnique('lab_results_version_unique');
        });
    }
};
