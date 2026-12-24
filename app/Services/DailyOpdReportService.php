<?php

namespace App\Services;

use App\Models\QueueToken;
use App\Models\Visit;
use App\Support\AgeBands;
use Illuminate\Support\Collection;

/** B14.1 — Daily OPD statistics: a derived rollup over `visits` (F-10,
 *  no snapshots). An attendance is any non-cancelled visit; "new" is the
 *  MoH convention — the patient's first-ever non-cancelled visit at
 *  this facility (branch scope decides "facility"); every later visit
 *  is a revisit. Cancelled check-ins are reported separately, never
 *  counted as attendances.
 *
 *  Wait time = consultation queue token `called_at − arrived_at`. */
class DailyOpdReportService
{
    /** The full report payload for $from–$to (Y-m-d, pre-resolved). */
    public function report(string $from, string $to): array
    {
        $visits = Visit::whereDate('arrived_at', '>=', $from)
            ->whereDate('arrived_at', '<=', $to)
            ->with([
                'patient:id,gender_id,dob,estimated_age_years,estimated_age_months,referral_source_id',
                'patient.gender:id,code,standard_code,name',
                'patient.referralSource:id,name',
                'doctorProfile:id,name',
            ])
            ->get();

        $attendances = $visits->where('status', '!=', 'cancelled')->values();
        $cancelled = $visits->where('status', 'cancelled')->values();

        // First-ever non-cancelled visit id per patient at this facility —
        // a visit matching it is a NEW attendance (MoH convention).
        $firstIds = Visit::whereIn('patient_id', $visits->pluck('patient_id')->unique())
            ->where('status', '!=', 'cancelled')
            ->selectRaw('patient_id, MIN(id) AS first_id')
            ->groupBy('patient_id')
            ->pluck('first_id', 'patient_id');

        $isNew = fn (Visit $v) => (int) ($firstIds[$v->patient_id] ?? 0) === (int) $v->id;

        return [
            'summary' => [
                'attendances' => $attendances->count(),
                'new' => $attendances->filter($isNew)->count(),
                'revisit' => $attendances->reject($isNew)->count(),
                'cancelled' => $cancelled->count(),
            ] + $this->waitStats($from, $to),
            'byDay' => $this->byDay($attendances, $cancelled, $isNew),
            'byType' => $this->countsBy($attendances, fn (Visit $v) => $v->visit_type),
            'byStatus' => $this->countsBy($visits, fn (Visit $v) => $v->status),
            'byReferralSource' => $this->countsBy($attendances,
                fn (Visit $v) => $v->patient?->referralSource?->name ?? 'Not recorded'),
            'byDoctor' => $this->byDoctor($attendances, $isNew),
            'ageSex' => $this->ageSexGrid($attendances, $isNew),
        ];
    }

    /** Wait stats for consultation queue tokens in the window. */
    protected function waitStats(string $from, string $to): array
    {
        $minutes = QueueToken::where('service_point', 'consultation')
            ->whereNotNull('called_at')
            ->whereHas('visit', fn ($q) => $q
                ->whereDate('arrived_at', '>=', $from)
                ->whereDate('arrived_at', '<=', $to))
            ->with('visit:id,arrived_at')
            ->get()
            ->map(fn (QueueToken $t) => max(0, $t->visit->arrived_at->diffInMinutes($t->called_at)));

        return [
            'wait_samples' => $minutes->count(),
            'wait_avg_minutes' => $minutes->count() ? round($minutes->avg(), 1) : null,
            'wait_median_minutes' => $minutes->count() ? round($minutes->median(), 1) : null,
            'wait_max_minutes' => $minutes->count() ? $minutes->max() : null,
        ];
    }

    protected function byDay(Collection $attendances, Collection $cancelled, callable $isNew): array
    {
        $days = $attendances->groupBy(fn (Visit $v) => $v->arrived_at->toDateString())
            ->map(fn (Collection $g, string $day) => [
                'date' => $day,
                'total' => $g->count(),
                'new' => $g->filter($isNew)->count(),
                'revisit' => $g->reject($isNew)->count(),
                'cancelled' => 0,
            ]);

        foreach ($cancelled->groupBy(fn (Visit $v) => $v->arrived_at->toDateString()) as $day => $g) {
            $row = $days->get($day, ['date' => $day, 'total' => 0, 'new' => 0, 'revisit' => 0, 'cancelled' => 0]);
            $row['cancelled'] = $g->count();
            $days[$day] = $row;
        }

        return $days->sortKeys()->values()->all();
    }

    protected function byDoctor(Collection $attendances, callable $isNew): array
    {
        return $attendances->groupBy(fn (Visit $v) => $v->doctorProfile?->name ?? 'Unassigned')
            ->map(fn (Collection $g, string $doctor) => [
                'doctor' => $doctor,
                'total' => $g->count(),
                'new' => $g->filter($isNew)->count(),
                'revisit' => $g->reject($isNew)->count(),
            ])
            ->sortByDesc('total')->values()->all();
    }

    /** The MoH return grid: one row per age band, male/female/other
     *  columns split new vs revisit. */
    protected function ageSexGrid(Collection $attendances, callable $isNew): array
    {
        $sex = fn (Visit $v) => match ($v->patient?->gender?->standard_code) {
            'M' => 'male', 'F' => 'female', default => 'other',
        };
        $band = fn (Visit $v) => AgeBands::label($v->patient?->ageYears());

        return collect(AgeBands::labels())
            ->map(function (string $bandLabel) use ($attendances, $band, $sex, $isNew) {
                $row = ['band' => $bandLabel, 'total' => 0];
                foreach (['male', 'female', 'other'] as $s) {
                    $cell = $attendances->filter(fn (Visit $v) => $band($v) === $bandLabel && $sex($v) === $s);
                    $row["{$s}_new"] = $cell->filter($isNew)->count();
                    $row["{$s}_revisit"] = $cell->reject($isNew)->count();
                    $row['total'] += $cell->count();
                }

                return $row;
            })
            ->filter(fn (array $r) => $r['total'] > 0 || $r['band'] !== AgeBands::UNKNOWN)
            ->values()->all();
    }

    /** Name → count rows, descending. */
    protected function countsBy(Collection $items, callable $key): array
    {
        return $items->groupBy($key)
            ->map(fn (Collection $g, $k) => ['name' => (string) $k, 'count' => $g->count()])
            ->sortByDesc('count')->values()->all();
    }

    /** Sectioned CSV rows (the ArAp convention — `--- SECTION ---` lines). */
    public function exportRows(array $report): array
    {
        $s = $report['summary'];
        $rows = [
            ['--- SUMMARY ---'],
            ['Attendances', 'New', 'Revisits', 'Cancelled', 'Avg wait (min)', 'Median wait (min)', 'Max wait (min)'],
            [$s['attendances'], $s['new'], $s['revisit'], $s['cancelled'],
                $s['wait_avg_minutes'], $s['wait_median_minutes'], $s['wait_max_minutes']],
            [],
            ['--- NEW VS REVISIT BY AGE BAND ---'],
            ['Age band', 'New M', 'New F', 'New O', 'Revisit M', 'Revisit F', 'Revisit O', 'Total'],
        ];
        foreach ($report['ageSex'] as $r) {
            $rows[] = [$r['band'], $r['male_new'], $r['female_new'], $r['other_new'],
                $r['male_revisit'], $r['female_revisit'], $r['other_revisit'], $r['total']];
        }

        $rows[] = [];
        $rows[] = ['--- BY VISIT TYPE ---'];
        $rows[] = ['Type', 'Count'];
        foreach ($report['byType'] as $r) {
            $rows[] = [$r['name'], $r['count']];
        }

        $rows[] = [];
        $rows[] = ['--- BY DAY ---'];
        $rows[] = ['Date', 'Attendances', 'New', 'Revisit', 'Cancelled'];
        foreach ($report['byDay'] as $r) {
            $rows[] = [$r['date'], $r['total'], $r['new'], $r['revisit'], $r['cancelled']];
        }

        $rows[] = [];
        $rows[] = ['--- BY REFERRAL SOURCE ---'];
        $rows[] = ['Source', 'Count'];
        foreach ($report['byReferralSource'] as $r) {
            $rows[] = [$r['name'], $r['count']];
        }

        $rows[] = [];
        $rows[] = ['--- BY DOCTOR ---'];
        $rows[] = ['Doctor', 'Attendances', 'New', 'Revisit'];
        foreach ($report['byDoctor'] as $r) {
            $rows[] = [$r['doctor'], $r['total'], $r['new'], $r['revisit']];
        }

        return $rows;
    }
}
