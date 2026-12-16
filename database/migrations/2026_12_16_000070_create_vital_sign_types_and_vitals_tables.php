<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** B4.1 — vitals capture: the A5.9 vital-sign-types catalog plus the
 *  per-visit readings it drives.
 *
 *  vital_sign_types — shared master shape (code/name/description/
 *  display_order/active + branch pivot) extended with unit, value_kind
 *  (number | bp | text) and the normal range used to flag readings.
 *
 *  vital_readings — one row per capture session on a visit (who/when).
 *  vital_values   — one row per measured type inside that session;
 *                   `value`/`value_2` carry the pair for 'bp' kinds
 *                   (systolic/diastolic), `value_text` for text kinds.
 *
 *  Rows are immutable clinical data — no update path; corrections are
 *  new readings (D-7 soft delete only for data cleanup). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vital_sign_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('unit', 20)->nullable();
            $table->string('value_kind', 15)->default('number'); // number | bp | text
            $table->decimal('normal_min', 8, 2)->nullable();
            $table->decimal('normal_max', 8, 2)->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('vital_sign_type_branch', function (Blueprint $table) {
            $table->foreignId('vital_sign_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['vital_sign_type_id', 'branch_id']);
        });

        Schema::create('vital_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('visit_id')->constrained('visits');
            $table->foreignId('taken_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('taken_at');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['visit_id', 'taken_at']);
            $table->index(['branch_id', 'taken_at']);
        });

        Schema::create('vital_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vital_reading_id')->constrained('vital_readings')->cascadeOnDelete();
            $table->foreignId('vital_sign_type_id')->constrained()->restrictOnDelete();
            $table->decimal('value', 8, 2)->nullable();      // number kind; systolic for bp
            $table->decimal('value_2', 8, 2)->nullable();    // diastolic for bp kind
            $table->string('value_text', 100)->nullable();   // text kind
            $table->timestamps();

            $table->unique(['vital_reading_id', 'vital_sign_type_id'], 'vital_values_reading_type_uq');
        });

        // Standard vitals for the seed company — mirrors the blood-group
        // master seed pattern; custom types join via the A5.9 page.
        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        if ($companyId) {
            $types = [
                ['bp',     'Blood Pressure',      'mmHg', 'bp',     90,   120],
                ['pulse',  'Pulse Rate',          'bpm',  'number', 60,  100],
                ['temp',   'Temperature',         '°C',   'number', 36.1, 37.5],
                ['rr',     'Respiratory Rate',    '/min', 'number', 12,  20],
                ['spo2',   'Oxygen Saturation',   '%',    'number', 95,  100],
                ['weight', 'Weight',              'kg',   'number', null, null],
                ['height', 'Height',              'cm',   'number', null, null],
            ];

            $order = 0;
            foreach ($types as [$code, $name, $unit, $kind, $min, $max]) {
                DB::table('vital_sign_types')->insert([
                    'company_id' => $companyId,
                    'code' => $code,
                    'name' => $name,
                    'unit' => $unit,
                    'value_kind' => $kind,
                    'normal_min' => $min,
                    'normal_max' => $max,
                    'display_order' => ++$order,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vital_values');
        Schema::dropIfExists('vital_readings');
        Schema::dropIfExists('vital_sign_type_branch');
        Schema::dropIfExists('vital_sign_types');
    }
};
