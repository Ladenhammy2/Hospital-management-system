<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** B5.14 — Growth / ANC / Chronic flowsheets.
 *
 *  patient_flowsheets — a grouping frame over vitals: one active
 *  flowsheet per patient+kind — enforced in the service under a
 *  row lock (MySQL has no partial indexes). `meta` JSON carries the
 *  kind's anchors: ANC keeps lmp/edd (+gravida/para), chronic
 *  optionally links a diagnosis.
 *
 *  vital_readings.flowsheet_id — readings JOIN a flowsheet at capture;
 *  no data is duplicated (the reading remains a visit-level act,
 *  B4.1's contract unchanged).
 *
 *  Also seeds the flowsheet observation types the stock catalogue
 *  lacks (fundal height, FHR, MUAC, head circumference, blood
 *  glucose, HbA1c) — same migration-seed convention as A5.9. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_flowsheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('patient_id')->constrained('patients');
            $table->string('kind', 20);                    // growth | anc | chronic
            $table->string('title', 120)->nullable();      // free label, esp. chronic
            $table->json('meta')->nullable();              // lmp/edd, gravida, diagnosis_id…
            $table->string('status', 20)->default('active'); // active | closed
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'kind', 'status']);
        });

        Schema::table('vital_readings', function (Blueprint $table) {
            $table->foreignId('flowsheet_id')->nullable()->after('visit_id')
                ->constrained('patient_flowsheets')->nullOnDelete();
        });

        // Flowsheet observation types missing from the seed catalogue —
        // live for the HQ company; other tenants add via the A5.9 page.
        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        if ($companyId) {
            $types = [
                ['fundal', 'Fundal Height',      'cm',     'number', null, null],
                ['fhr',    'Fetal Heart Rate',   'bpm',    'number', 110, 160],
                ['muac',   'MUAC',               'cm',     'number', null, null],
                ['hc',     'Head Circumference', 'cm',     'number', null, null],
                ['bgl',    'Blood Glucose',      'mmol/L', 'number', 3.9, 11.0],
                ['hba1c',  'HbA1c',              '%',      'number', null, 7.0],
            ];
            $max = DB::table('vital_sign_types')->where('company_id', $companyId)->max('display_order') ?? 0;
            foreach ($types as [$code, $name, $unit, $kind, $min, $maxv]) {
                if (DB::table('vital_sign_types')->where('company_id', $companyId)->where('code', $code)->exists()) {
                    continue;
                }
                DB::table('vital_sign_types')->insert([
                    'company_id' => $companyId,
                    'code' => $code,
                    'name' => $name,
                    'unit' => $unit,
                    'value_kind' => $kind,
                    'normal_min' => $min,
                    'normal_max' => $maxv,
                    'display_order' => ++$max,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('vital_readings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('flowsheet_id');
        });
        Schema::dropIfExists('patient_flowsheets');
    }
};
