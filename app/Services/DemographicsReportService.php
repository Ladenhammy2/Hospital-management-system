<?php

namespace App\Services;

use App\Models\Patient;
use App\Support\AgeBands;
use Illuminate\Support\Collection;

/** B14.3 — Demographic reports: two lenses over `patients` (F-10 derived):
 *
 *  window — patients whose `registered_at` falls in the range (new
 *  registrations: who joined, when, from where);
 *
 *  census — every patient record registered on or before the range end
 *  with no `merged_into_id` (merged records are duplicates carried on
 *  the survivor, not people). The registered base at that date; status
 *  (active/dormant/deceased) is not filtered — a census describes the
 *  register, not the living.
 *
 *  Age bands come from config('clinic.report_age_bands') via AgeBands;
 *  gender buckets map the HL7 `standard_code` (M/F → male/female,
 *  O/U/anything else → other). */
class DemographicsReportService
{
    /** The full report payload for $from–$to (Y-m-d, pre-resolved). */
    public function report(string $from, string $to): array
    {
        $with = [
            'gender:id,code,standard_code,name',
            'category:id,name',
            'location:id,name,level',
            'referralSource:id,name',
        ];

        $window = Patient::with($with)
            ->whereDate('registered_at', '>=', $from)
            ->whereDate('registered_at', '<=', $to)
            ->get();

        $census = Patient::with($with)
            ->where('registered_at', '<=', $to.' 23:59:59')
            ->whereNull('merged_into_id')
            ->get();

        return [
            'summary' => [
                'registered' => $window->count(),
                'census' => $census->count(),
                'median_age_years' => $this->medianAge($census),
                'female_pct' => $this->femalePct($census),
            ],
            'window' => [
                'byDay' => $this->byDay($window),
                'ageSex' => $this->ageSexGrid($window),
                'byCategory' => $this->countsBy($window, fn (Patient $p) => $p->category?->name ?? 'Not recorded'),
                'byReferralSource' => $this->countsBy($window, fn (Patient $p) => $p->referralSource?->name ?? 'Not recorded'),
                'byLocation' => $this->byLocation($window),
            ],
            'census' => [
                'ageSex' => $this->ageSexGrid($census),
                'byCategory' => $this->countsBy($census, fn (Patient $p) => $p->category?->name ?? 'Not recorded'),
                'byLocation' => $this->byLocation($census),
            ],
        ];
    }

    protected function byDay(Collection $patients): array
    {
        return $patients->groupBy(fn (Patient $p) => $p->registered_at->toDateString())
            ->map(fn (Collection $g, string $day) => ['date' => $day, 'count' => $g->count()])
            ->sortKeys()->values()->all();
    }

    /** Age band × sex matrix: one row per band, male/female/other counts. */
    protected function ageSexGrid(Collection $patients): array
    {
        $sex = fn (Patient $p) => match ($p->gender?->standard_code) {
            'M' => 'male', 'F' => 'female', default => 'other',
        };

        return collect(AgeBands::labels())
            ->map(function (string $band) use ($patients, $sex) {
                $cell = $patients->filter(fn (Patient $p) => AgeBands::label($p->ageYears()) === $band);
                $row = ['band' => $band, 'total' => $cell->count()];
                foreach (['male', 'female', 'other'] as $s) {
                    $row[$s] = $cell->filter(fn (Patient $p) => $sex($p) === $s)->count();
                }

                return $row;
            })
            ->filter(fn (array $r) => $r['total'] > 0 || $r['band'] !== AgeBands::UNKNOWN)
            ->values()->all();
    }

    protected function byLocation(Collection $patients): array
    {
        return $patients->groupBy(fn (Patient $p) => $p->location?->name ?? 'Not recorded')
            ->map(fn (Collection $g, string $name) => [
                'location' => $name,
                'level' => $g->first()->location?->level,
                'count' => $g->count(),
            ])
            ->sortByDesc('count')->values()->all();
    }

    protected function countsBy(Collection $items, callable $key): array
    {
        return $items->groupBy($key)
            ->map(fn (Collection $g, $k) => ['name' => (string) $k, 'count' => $g->count()])
            ->sortByDesc('count')->values()->all();
    }

    /** Median age of the census — null when no ages are recorded. */
    protected function medianAge(Collection $census): ?float
    {
        $ages = $census->map(fn (Patient $p) => $p->ageYears())->filter(fn ($a) => $a !== null);

        return $ages->isEmpty() ? null : round($ages->median(), 1);
    }

    /** % of the census whose gender standard_code is F — null when
     *  nobody's sex is recorded. */
    protected function femalePct(Collection $census): ?float
    {
        $sexed = $census->filter(fn (Patient $p) => in_array($p->gender?->standard_code, ['M', 'F'], true));
        if ($sexed->isEmpty()) {
            return null;
        }

        return round($sexed->filter(fn (Patient $p) => $p->gender->standard_code === 'F')->count() / $sexed->count() * 100, 1);
    }

    /** Sectioned CSV rows (the ArAp convention — `--- SECTION ---` lines). */
    public function exportRows(array $report): array
    {
        $s = $report['summary'];
        $rows = [
            ['--- SUMMARY ---'],
            ['Registered in window', 'Census (registered base)', 'Median age (years)', 'Female %'],
            [$s['registered'], $s['census'], $s['median_age_years'], $s['female_pct']],
            [],
            ['--- REGISTRATIONS BY DAY ---'],
            ['Date', 'Registrations'],
        ];
        foreach ($report['window']['byDay'] as $r) {
            $rows[] = [$r['date'], $r['count']];
        }

        foreach ([['--- AGE x SEX — REGISTRATIONS IN WINDOW ---', $report['window']['ageSex']],
            ['--- AGE x SEX — CENSUS ---', $report['census']['ageSex']]] as [$title, $grid]) {
            $rows[] = [];
            $rows[] = [$title];
            $rows[] = ['Age band', 'Male', 'Female', 'Other', 'Total'];
            foreach ($grid as $r) {
                $rows[] = [$r['band'], $r['male'], $r['female'], $r['other'], $r['total']];
            }
        }

        foreach ([['--- BY CATEGORY — WINDOW ---', 'Category', $report['window']['byCategory']],
            ['--- BY REFERRAL SOURCE — WINDOW ---', 'Source', $report['window']['byReferralSource']],
            ['--- BY LOCATION — WINDOW ---', 'Location', $report['window']['byLocation']],
            ['--- BY CATEGORY — CENSUS ---', 'Category', $report['census']['byCategory']],
            ['--- BY LOCATION — CENSUS ---', 'Location', $report['census']['byLocation']]] as [$title, $nameCol, $rows2]) {
            $rows[] = [];
            $rows[] = [$title];
            $rows[] = [$nameCol, 'Count'];
            foreach ($rows2 as $r) {
                $rows[] = [$r['name'] ?? $r['location'], $r['count']];
            }
        }

        return $rows;
    }
}
