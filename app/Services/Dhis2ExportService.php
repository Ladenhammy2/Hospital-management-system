<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Diagnosis;
use App\Models\User;
use App\Models\Visit;
use App\Support\AgeBands;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** B14.10 — MoH / DHIS2 monthly aggregate export. Produces a DHIS2
 *  dataValueSet for one month: {period: yyyyMM, orgUnit} + flat
 *  dataValues[] of {dataElement, categoryOptionCombo, value} —
 *  morbidity cells (ICD × age-band × sex, sharing B14.2's case
 *  definition) plus OPD attendance indicators under the default
 *  combo. All identifiers are CODES (idScheme=CODE); ministry UIDs
 *  map through config/dhis2.php. Aggregate-only — no patient-level
 *  data leaves, so S-16's watermark clause doesn't apply; provenance
 *  rides the storedby/lastupdated columns instead. */
class Dhis2ExportService
{
    /** Morbidity disaggregated to band × sex CELLS — DHIS2 needs the
     *  cross-product, not B14.2's separate band/sex totals. */
    public function __construct(private MorbidityReportService $morbidity) {}

    /** Resolve + validate a 'Y-m' param → [firstDay, lastDay, yyyyMM]. */
    public function resolveMonth(string $month): array
    {
        try {
            $m = Carbon::createFromFormat('!Y-m', $month);
        } catch (\Throwable) {
            $m = null;
        }
        if (! $m || $m->format('Y-m') !== $month) {
            throw ValidationException::withMessages(['month' => 'The reporting month must be in YYYY-MM format.']);
        }
        if ($m->copy()->startOfMonth()->gt(now()->startOfMonth())) {
            throw ValidationException::withMessages(['month' => 'Future months cannot be exported.']);
        }

        return [$m->copy()->startOfMonth(), $m->copy()->endOfMonth(), $m->format('Ym')];
    }

    /** The export dataset for a 'Y-m' month. */
    public function dataset(string $month): array
    {
        [$first, $last, $period] = $this->resolveMonth($month);
        $emitZeros = (bool) config('dhis2.emit_zeros', false);
        [$orgUnit, $orgUnitSource] = $this->orgUnit();

        $cases = $this->morbidity->cases($first->toDateString(), $last->toDateString());

        // --- Morbidity cells: ICD × age-band × sex. ---
        $cells = $cases->groupBy(fn (Diagnosis $d) => implode('|', [
            $d->diagnosis_code_id,
            AgeBands::slug($d->encounter?->visit?->patient?->ageYears()),
            self::sex($d),
        ]));

        $values = $cells->map(fn (Collection $g, string $key) => [
            'section' => 'morbidity',
            'dataElement' => self::elementCode($g->first()->code?->code ?? 'UNKNOWN'),
            'categoryOptionCombo' => self::comboCode(explode('|', $key)[1], explode('|', $key)[2]),
            'value' => $g->count(),
            'label' => ($g->first()->code?->code ?? '?').' — '.($g->first()->code?->name ?? 'Unknown'),
            'cell' => explode('|', $key)[1].' · '.explode('|', $key)[2],
        ]);

        // --- Attendance indicators: OPD visits in-month. ---
        $indicators = $this->indicators($first, $last);

        // Zeros: morbidity cells only exist where counted (groupBy) —
        // emit_zeros pads the reported codes' full band×sex rows.
        if ($emitZeros) {
            $byCode = $cases->groupBy('diagnosis_code_id');
            $slugs = self::bandSlugs();
            foreach ($byCode as $codeCases) {
                $c = $codeCases->first();
                foreach ($slugs as $slug) {
                    foreach (['M', 'F', 'O'] as $sx) {
                        $has = $values->contains(fn ($v) =>
                            $v['section'] === 'morbidity'
                            && $v['dataElement'] === self::elementCode($c->code?->code ?? 'UNKNOWN')
                            && $v['categoryOptionCombo'] === self::comboCode($slug, $sx));
                        if (! $has) {
                            $values->push([
                                'section' => 'morbidity',
                                'dataElement' => self::elementCode($c->code?->code ?? 'UNKNOWN'),
                                'categoryOptionCombo' => self::comboCode($slug, $sx),
                                'value' => 0,
                                'label' => ($c->code?->code ?? '?').' — '.($c->code?->name ?? 'Unknown'),
                                'cell' => $slug.' · '.$sx,
                            ]);
                        }
                    }
                }
            }
        }

        foreach ($indicators as $key => $count) {
            $values->push([
                'section' => 'indicator',
                'dataElement' => config("dhis2.indicators.{$key}", strtoupper($key)),
                'categoryOptionCombo' => config('dhis2.combos.default', 'default'),
                'value' => $count,
                'label' => ucwords(str_replace('_', ' ', $key)),
                'cell' => '—',
            ]);
        }

        $values = $values->sortBy([
            fn ($v) => $v['section'] === 'morbidity' ? 0 : 1,
            'dataElement', 'categoryOptionCombo',
        ])->values();

        return [
            'dataSet' => config('dhis2.dataset', 'MOH_OPD_MONTHLY'),
            'period' => $period,
            'month' => $first->format('Y-m'),
            'partial' => now()->lt($last),
            'orgUnit' => $orgUnit,
            'orgUnitSource' => $orgUnitSource,
            'dataValues' => $values->all(),
            'meta' => [
                'values' => $values->count(),
                'elements' => $values->pluck('dataElement')->unique()->count(),
                'diseases' => $cases->pluck('diagnosis_code_id')->unique()->count(),
                'morbidity_values' => $values->where('section', 'morbidity')->count(),
                'indicator_values' => $values->where('section', 'indicator')->count(),
            ],
        ];
    }

    /** OPD attendance counts for the month — new = the patient's
     *  first-ever non-cancelled visit (B14.1's MoH convention). */
    private function indicators(Carbon $first, Carbon $last): array
    {
        $visits = Visit::whereDate('arrived_at', '>=', $first->toDateString())
            ->whereDate('arrived_at', '<=', $last->toDateString())
            ->with('patient:id,gender_id', 'patient.gender:id,standard_code')
            ->get();
        $attend = $visits->where('status', '!=', 'cancelled')->values();

        $firstIds = Visit::whereIn('patient_id', $attend->pluck('patient_id')->unique())
            ->where('status', '!=', 'cancelled')
            ->selectRaw('patient_id, MIN(id) AS first_id')
            ->groupBy('patient_id')
            ->pluck('first_id', 'patient_id');
        $isNew = fn (Visit $v) => (int) ($firstIds[$v->patient_id] ?? 0) === (int) $v->id;
        $sexOf = fn (Visit $v) => $v->patient?->gender?->standard_code;

        return [
            'visits_total' => $attend->count(),
            'visits_new' => $attend->filter($isNew)->count(),
            'visits_revisit' => $attend->reject($isNew)->count(),
            'visits_male' => $attend->filter(fn ($v) => $sexOf($v) === 'M')->count(),
            'visits_female' => $attend->filter(fn ($v) => $sexOf($v) === 'F')->count(),
            'visits_unknown_sex' => $attend->reject(fn ($v) => in_array($sexOf($v), ['M', 'F'], true))->count(),
        ];
    }

    /** orgUnit code + how it was resolved: explicit config → the
     *  branch's location moh_code → the branch code itself. */
    private function orgUnit(): array
    {
        if ($ou = config('dhis2.org_unit')) {
            return [$ou, 'config'];
        }
        $branch = TenantContext::branch() ?? Branch::find(TenantContext::branchId());
        $moh = $branch?->locations()->whereNotNull('locations.moh_code')
            ->orderBy('locations.id')->value('moh_code');
        if ($moh) {
            return [$moh, 'location'];
        }

        return [$branch?->code ?? 'UNKNOWN', 'branch'];
    }

    private static function sex(Diagnosis $d): string
    {
        return match ($d->encounter?->visit?->patient?->gender?->standard_code) {
            'M' => 'M', 'F' => 'F', default => 'O',
        };
    }

    private static function elementCode(string $icd): string
    {
        // Array access, not config() dot-notation — ICD codes contain
        // dots ('J06.9') which would traverse into nested keys.
        return config('dhis2.icd_map')[$icd]
            ?? config('dhis2.element_prefix', 'DX_').$icd;
    }

    private static function comboCode(string $bandSlug, string $sex): string
    {
        return config('dhis2.combos.map')["{$bandSlug}_{$sex}"]
            ?? strtr(config('dhis2.combos.template', 'AGE_{band}_{sex}'),
                ['{band}' => $bandSlug, '{sex}' => $sex]);
    }

    private static function bandSlugs(): array
    {
        return AgeBands::slugs();
    }

    /** Canonical DHIS2 JSON payload — the file /api/dataValueSets
     *  accepts, and the shape a future `dhis2` integration key posts. */
    public function payload(array $d): array
    {
        return [
            'dataSet' => $d['dataSet'],
            'completeDate' => now()->toDateString(),
            'period' => $d['period'],
            'orgUnit' => $d['orgUnit'],
            'dataValues' => collect($d['dataValues'])->map(fn ($v) => [
                'dataElement' => $v['dataElement'],
                'categoryOptionCombo' => $v['categoryOptionCombo'],
                'value' => $v['value'],
            ])->values()->all(),
        ];
    }

    /** DHIS2 CSV import rows — the canonical header the import-export
     *  app expects; storedby/lastupdated carry the audit provenance
     *  inside the file itself (S-16, no patient data → no watermark). */
    public function csvRows(array $d, ?User $user): array
    {
        $rows = [['dataelement', 'period', 'orgunit', 'catoptcombo', 'attroptcombo', 'value', 'storedby', 'lastupdated', 'comment']];
        $now = now()->toIso8601String();
        foreach ($d['dataValues'] as $v) {
            $rows[] = [
                $v['dataElement'], $d['period'], $d['orgUnit'], $v['categoryOptionCombo'],
                '', $v['value'], $user?->username ?? $user?->name ?? 'system', $now, $v['label'],
            ];
        }

        return $rows;
    }
}
