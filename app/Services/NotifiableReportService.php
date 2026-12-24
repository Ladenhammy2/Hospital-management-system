<?php

namespace App\Services;

use App\Models\Diagnosis;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** B14.9 — Notifiable disease / surveillance report: the epidemic
 *  feed over `diagnoses.notifiable` (the C-7 stamp applied at entry —
 *  branch_id + notifiable is indexed for exactly this read).
 *
 *  Same case rules as morbidity (B14.2): `type ∈ {primary, provisional}`,
 *  `status = active`, attendance date = the encounter's visit
 *  `arrived_at`. Rows aggregate by ISO-8601 week; a case register keeps
 *  line-level detail — surveillance is per-case, not per-aggregate. */
class NotifiableReportService
{
    /** The full report payload for $from–$to (Y-m-d, pre-resolved). */
    public function report(string $from, string $to): array
    {
        $diagnoses = Diagnosis::where('notifiable', true)
            ->whereIn('type', MorbidityReportService::COUNTED_TYPES)
            ->where('status', 'active')
            ->whereHas('encounter.visit', fn ($q) => $q
                ->whereDate('arrived_at', '>=', $from)
                ->whereDate('arrived_at', '<=', $to))
            ->with([
                'code:id,code,name',
                'encounter:id,visit_id,doctor_profile_id',
                'encounter.visit:id,patient_id,visit_number,arrived_at',
                'encounter.visit.patient:id,mrn,first_name,middle_name,last_name,gender_id,dob,estimated_age_years,estimated_age_months',
                'encounter.visit.patient.gender:id,standard_code',
                'encounter.doctorProfile:id,name',
            ])
            ->orderBy('created_at')->get();

        // Same dedupe as morbidity — one case per encounter × code.
        $cases = $diagnoses
            ->unique(fn (Diagnosis $d) => $d->encounter_id.':'.($d->diagnosis_code_id ?? 'ft:'.mb_strtolower(trim($d->other_diagnosis ?? ''))))
            ->values();

        return [
            'summary' => [
                'cases' => $cases->count(),
                'diseases' => $cases->map(fn (Diagnosis $d) => $d->diagnosis_code_id ?? $d->other_diagnosis)->unique()->count(),
                'weeks_with_cases' => $cases->map(fn (Diagnosis $d) => $this->weekOf($d)['week'])->unique()->count(),
                'latest' => $cases->map(fn (Diagnosis $d) => $d->encounter?->visit?->arrived_at)->max()?->toDateString(),
            ],
            'byWeek' => $this->byWeek($cases),
            'byDisease' => $this->byDisease($cases),
            'cases' => $cases->map(fn (Diagnosis $d) => $this->caseLine($d))->all(),
        ];
    }

    /** ISO week key + its Monday label for one case. */
    protected function weekOf(Diagnosis $d): array
    {
        $at = $d->encounter?->visit?->arrived_at ?? $d->created_at;

        return [
            'week' => $at->format('o-\WW'),
            'week_start' => Carbon::parse($at)->startOfWeek(Carbon::MONDAY)->toDateString(),
        ];
    }

    /** Long-form weekly rows: disease × ISO week with demographic cuts —
     *  survives a year of week columns without going wide. */
    protected function byWeek(Collection $cases): array
    {
        return $cases->groupBy(fn (Diagnosis $d) => $this->weekOf($d)['week'].'|'.$this->diseaseName($d))
            ->map(function (Collection $g, string $key) {
                $first = $g->first();
                [$week] = explode('|', $key);
                $row = [
                    'week' => $week,
                    'week_start' => $this->weekOf($first)['week_start'],
                    'disease' => $this->diseaseName($first),
                    'male' => 0, 'female' => 0, 'other' => 0,
                    'under5' => 0, 'five_plus' => 0, 'age_unknown' => 0,
                    'cases' => $g->count(),
                ];
                foreach ($g as $d) {
                    $sex = $d->encounter?->visit?->patient?->gender?->standard_code;
                    $row[match ($sex) { 'M' => 'male', 'F' => 'female', default => 'other' }]++;
                    $age = $d->encounter?->visit?->patient?->ageYears();
                    $row[match (true) { $age === null => 'age_unknown', $age < 5 => 'under5', default => 'five_plus' }]++;
                }

                return $row;
            })
            ->sortBy([['week', 'desc'], ['disease', 'asc'], ['cases', 'desc']])
            ->values()->all();
    }

    /** Disease rollup — the "what's circulating" list. */
    protected function byDisease(Collection $cases): array
    {
        return $cases->groupBy(fn (Diagnosis $d) => $this->diseaseName($d))
            ->map(fn (Collection $g, string $name) => ['disease' => $name, 'cases' => $g->count()])
            ->sortByDesc('cases')->values()->all();
    }

    protected function diseaseName(Diagnosis $d): string
    {
        return $d->code ? "{$d->code->code} — {$d->code->name}" : ($d->other_diagnosis ?? 'Uncoded');
    }

    /** The statutory line list — one surveillance row per case. */
    protected function caseLine(Diagnosis $d): array
    {
        $p = $d->encounter?->visit?->patient;
        $at = $d->encounter?->visit?->arrived_at ?? $d->created_at;

        return [
            'date' => $at->toDateString(),
            'week' => $this->weekOf($d)['week'],
            'disease' => $this->diseaseName($d),
            'mrn' => $p?->mrn,
            'patient' => $p?->fullName(),
            'age' => $p?->ageLabel(),
            'sex' => $p?->gender?->standard_code,
            'doctor' => $d->encounter?->doctorProfile?->name,
            'visit' => $d->encounter?->visit?->visit_number,
            'notes' => $d->notes,
        ];
    }

    /** Sectioned CSV rows — summary, weekly long form, then the full
     *  line list with identifiers (the statutory export). */
    public function exportRows(array $report): array
    {
        $s = $report['summary'];
        $rows = [
            ['--- SUMMARY ---'],
            ['Cases', 'Notifiable diseases', 'Weeks with cases', 'Latest case'],
            [$s['cases'], $s['diseases'], $s['weeks_with_cases'], $s['latest']],
            [],
            ['--- WEEKLY SURVEILLANCE ---'],
            ['ISO week', 'Week start', 'Disease', 'M', 'F', 'O', 'Under 5', '5+', 'Age unknown', 'Cases'],
        ];
        foreach ($report['byWeek'] as $r) {
            $rows[] = [$r['week'], $r['week_start'], $r['disease'],
                $r['male'], $r['female'], $r['other'],
                $r['under5'], $r['five_plus'], $r['age_unknown'], $r['cases']];
        }

        $rows[] = [];
        $rows[] = ['--- CASE REGISTER ---'];
        $rows[] = ['Date', 'Week', 'Disease', 'MRN', 'Patient', 'Age', 'Sex', 'Doctor', 'Visit', 'Notes'];
        foreach ($report['cases'] as $r) {
            $rows[] = [$r['date'], $r['week'], $r['disease'], $r['mrn'], $r['patient'],
                $r['age'], $r['sex'], $r['doctor'], $r['visit'], $r['notes']];
        }

        return $rows;
    }
}
