<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A5.13 + B5.15 — the vaccine catalogue and the patient vaccination
 *  record.
 *
 *  vaccines      — shared master shape (code/name/description/
 *                  display_order/active + branch pivot) extended with
 *                  the schedule fields a card derives from: doses in
 *                  course and the minimum interval between them.
 *  vaccinations  — one row per administered/recorded dose. Corrections
 *                  are void + re-record, never edits (append-only
 *                  clinical data, D-7). `next_due_at` is the scheduled
 *                  follow-up snapshot — derived from the vaccine's
 *                  interval at record time (D-8), the reminder surface
 *                  B15 will later broadcast. Doses beyond the catalogue
 *                  schedule are allowed and flagged `catch_up` —
 *                  real-world catch-up campaigns exist. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vaccines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->unsignedSmallInteger('doses_in_schedule')->default(1);
            $table->unsignedSmallInteger('min_interval_days')->nullable(); // between doses
            $table->string('target_group', 60)->nullable();   // '0–5y', 'pregnancy', 'adult'…
            $table->string('route', 30)->nullable();          // IM / oral / SC / ID
            $table->string('site', 60)->nullable();           // 'left deltoid'…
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

        Schema::create('vaccine_branch', function (Blueprint $table) {
            $table->foreignId('vaccine_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['vaccine_id', 'branch_id']);
        });

        Schema::create('vaccinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('vaccine_id')->constrained('vaccines');
            $table->unsignedSmallInteger('dose_no')->default(1);
            $table->boolean('catch_up')->default(false); // beyond catalogue schedule
            $table->timestamp('administered_at');
            $table->foreignId('visit_id')->nullable()->constrained('visits')->nullOnDelete();
            $table->string('vaccinator', 100)->nullable(); // who gave it — esp. external records
            $table->string('lot', 60)->nullable();
            $table->string('site', 60)->nullable();
            $table->string('adverse_note', 500)->nullable();
            $table->timestamp('next_due_at')->nullable();   // interval snapshot (D-8)
            $table->string('status', 20)->default('posted'); // posted | voided
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'status']);
            $table->index(['branch_id', 'next_due_at']);
        });

        // KEPI-style starter set for the seed company — the master page
        // carries everything else; schedule fields make the card work.
        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        if ($companyId) {
            $vaccines = [
                ['BCG',    'BCG (Tuberculosis)',            1, null, 'birth',        'ID',    'left upper arm', 1],
                ['OPV0',   'OPV 0 (Oral Polio, birth)',     1, null, 'birth',        'oral',  null,             2],
                ['OPV',    'OPV (Oral Polio)',              3, 28,   '0–5y',         'oral',  null,             3],
                ['PENTA',  'Pentavalent (DPT-HepB-Hib)',    3, 28,   '0–5y',         'IM',    'anterolateral thigh', 4],
                ['PCV',    'PCV 10 (Pneumococcal)',         3, 28,   '0–5y',         'IM',    'anterolateral thigh', 5],
                ['ROTA',   'Rotavirus',                     2, 28,   '0–1y',         'oral',  null,             6],
                ['MR',     'Measles-Rubella (MR)',          2, 270,  '0–5y',         'SC',    'left upper arm', 7],
                ['TD',     'Td (Tetanus-Diphtheria)',       5, 30,   'pregnancy/adult', 'IM', 'deltoid',       8],
                ['HPV',    'HPV (Human Papillomavirus)',    2, 180,  '10–14y girls', 'IM',    'deltoid',        9],
                ['COVID',  'COVID-19',                      2, 28,   'adult',        'IM',    'deltoid',       10],
                ['YF',     'Yellow Fever',                  1, null, '≥9m / travel', 'SC',    'deltoid',       11],
                ['FLU',    'Influenza (seasonal)',          1, null, 'adult/risk',   'IM',    'deltoid',       12],
            ];
            foreach ($vaccines as [$code, $name, $doses, $interval, $target, $route, $site, $order]) {
                DB::table('vaccines')->insert([
                    'company_id' => $companyId,
                    'code' => $code,
                    'name' => $name,
                    'doses_in_schedule' => $doses,
                    'min_interval_days' => $interval,
                    'target_group' => $target,
                    'route' => $route,
                    'site' => $site,
                    'display_order' => $order,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vaccinations');
        Schema::dropIfExists('vaccine_branch');
        Schema::dropIfExists('vaccines');
    }
};
