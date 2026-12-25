<?php

namespace App\Services;

use App\Models\Diagnosis;
use App\Support\AgeBands;
use Illuminate\Support\Collection;

/** B14.2 — Morbidity report: the MoH disease × age-band return over
 *  `diagnoses` (F-10 derived). A "case" is one (encounter × diagnosis
 *  code) — the same disease recorded on two separate visits counts
 *  twice (the return counts attendances, not people); the same code
 *  twice on one encounter counts once.
 *
 *  Scope: `type ∈ {primary, provisional}` — differential rows are
 *  hypotheses, not morbidity; `status = active` (withdrawn excluded,
 *  D-7). The attendance date is the encounter's visit `arrived_at`
 *  (consistent with B14.1). Free-text `other_diagnosis` rows can't
 *  join the ICD grid — they surface in their own register. */
class MorbidityReportService
{
    /** Diagnosis types that count as morbidity. */
    public const COUNTED_TYPES = ['primary', 'provisional'];

    /** The full report payload for $from–$to (Y-m-d, pre-resolved). */
    public function report(string $from, string $to): array
    {
        $diagnoses = $this->windowed($from, $to)->get();

        // A case = one encounter × one code — dedupe repeated entries of
        // the same code on the same encounter, keep the first row for
        // patient context.
        $cases = self::dedupeCases($diagnoses);
        $freetext = $diagnoses->filter(fn (Diagnosis $d) => $d->diagnosis_code_id === null)->values();

        return [
            'summary' => [
                'cases' => $cases->count() + $freetext->count(),
                'coded_cases' => $cases->count(),
                'freetext_cases' => $freetext->count(),
                'encounters' => $diagnoses->pluck('encounter_id')->unique()->count(),
                'patients' => $diagnoses->map(fn (Diagnosis $d) => $d->encounter?->visit?->patient_id)->filter()->unique()->count(),
                'diseases' => $cases->pluck('diagnosis_code_id')->unique()->count(),
            ],
            'bandLabels' => AgeBands::labels(),
            'grid' => $this->grid($cases),
            'freetext' => $this->freetext($freetext),
            'byType' => $this->byType($diagnoses),
        ];
    }

    /** The deduped coded-case collection (encounter × code) for the
     *  window — B14.10's DHIS2 export consumes this directly so "what
     *  counts as a case" is defined in exactly one place. */
    public function cases(string $from, string $to): Collection
    {
        return self::dedupeCases($this->windowed($from, $to)->get());
    }

    private static function dedupeCases(Collection $diagnoses): Collection
    {
        return $diagnoses
            ->filter(fn (Diagnosis $d) => $d->diagnosis_code_id !== null)
            ->unique(fn (Diagnosis $d) => $d->encounter_id.':'.$d->diagnosis_code_id)
            ->values();
    }

    /** Active, morbidity-counted diagnoses whose encounter's visit
     *  arrived in the window. */
    protected function windowed(string $from, string $to)
    {
        return Diagnosis::whereIn('type', self::COUNTED_TYPES)
            ->where('status', 'active')
            ->whereHas('encounter.visit', fn ($q) => $q
                ->whereDate('arrived_at', '>=', $from)
                ->whereDate('arrived_at', '<=', $to))
            ->with([
                'code:id,code,name',
                'encounter:id,visit_id',
                'encounter.visit:id,patient_id,arrived_at',
                'encounter.visit.patient:id,gender_id,dob,estimated_age_years,estimated_age_months',
                'encounter.visit.patient.gender:id,standard_code',
            ]);
    }

    /** The MoH matrix: disease rows × age-band columns + M/F/O + total. */
    protected function grid(Collection $cases): array
    {
        $band = fn (Diagnosis $d) => AgeBands::label($d->encounter?->visit?->patient?->ageYears());
        $sex = fn (Diagnosis $d) => match ($d->encounter?->visit?->patient?->gender?->standard_code) {
            'M' => 'male', 'F' => 'female', default => 'other',
        };

        return $cases->groupBy('diagnosis_code_id')
            ->map(function (Collection $g) use ($band, $sex) {
                $first = $g->first();
                $row = [
                    'code' => $first->code?->code ?? '—',
                    'name' => $first->code?->name ?? 'Unknown code',
                    'bands' => collect(AgeBands::labels())->mapWithKeys(fn ($b) => [$b => 0])->all(),
                    'male' => 0, 'female' => 0, 'other' => 0,
                    'total' => $g->count(),
                ];
                foreach ($g as $d) {
                    $row['bands'][$band($d)]++;
                    $row[$sex($d)]++;
                }

                return $row;
            })
            ->sortByDesc('total')->values()->all();
    }

    /** Uncoded free-text cases grouped by normalised text. */
    protected function freetext(Collection $rows): array
    {
        return $rows->groupBy(fn (Diagnosis $d) => mb_strtolower(trim($d->other_diagnosis ?? '')))
            ->map(fn (Collection $g, string $text) => [
                'text' => $g->first()->other_diagnosis ?? '—',
                'cases' => $g->count(),
            ])
            ->sortByDesc('cases')->values()->all();
    }

    /** Type transparency row — primary vs provisional counts in-window. */
    protected function byType(Collection $diagnoses): array
    {
        return $diagnoses->groupBy('type')
            ->map(fn (Collection $g, string $type) => ['name' => $type, 'count' => $g->count()])
            ->sortBy('name')->values()->all();
    }

    /** Sectioned CSV rows (ArAp convention). The matrix pivots long —
     *  code × band per line — since CSV has no column groups. */
    public function exportRows(array $report): array
    {
        $s = $report['summary'];
        $rows = [
            ['--- SUMMARY ---'],
            ['Cases', 'Coded', 'Free-text', 'Encounters', 'Patients', 'Diseases'],
            [$s['cases'], $s['coded_cases'], $s['freetext_cases'], $s['encounters'], $s['patients'], $s['diseases']],
            [],
            ['--- MORBIDITY GRID ---'],
            array_merge(['ICD code', 'Disease'], $report['bandLabels'], ['Male', 'Female', 'Other', 'Total']),
        ];
        foreach ($report['grid'] as $r) {
            $rows[] = array_merge(
                [$r['code'], $r['name']],
                array_map(fn ($b) => $r['bands'][$b], $report['bandLabels']),
                [$r['male'], $r['female'], $r['other'], $r['total']]
            );
        }

        $rows[] = [];
        $rows[] = ['--- FREE-TEXT DIAGNOSES ---'];
        $rows[] = ['Text', 'Cases'];
        foreach ($report['freetext'] as $r) {
            $rows[] = [$r['text'], $r['cases']];
        }

        return $rows;
    }
}
