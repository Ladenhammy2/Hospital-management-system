<?php

namespace App\Support;

/** Shared age-band bucketing for reports — the bands live in
 *  config('clinic.report_age_bands') as [low, high] pairs so every
 *  report (B14.1/B14.3 now, B14.2 morbidity next) groups identically.
 *  Labels derive from the bounds: [0,0] → "Under 1", [1,4] → "1–4",
 *  [60,null] → "60+". Unknown ages land in "Not recorded". */
class AgeBands
{
    public const UNKNOWN = 'Not recorded';

    /** Ordered band labels — init grid rows from this so empty bands
     *  still appear in the report. */
    public static function labels(): array
    {
        return array_merge(
            array_map(fn (array $b) => self::bandLabel($b), self::bands()),
            [self::UNKNOWN]
        );
    }

    /** Every band's slug in order — pairs with labels(). */
    public static function slugs(): array
    {
        return array_merge(
            array_map(fn (array $b) => $b[1] === null ? "{$b[0]}P" : "{$b[0]}_{$b[1]}", self::bands()),
            ['UNKNOWN']
        );
    }

    /** Stable machine code for the band an age falls into — '0_0',
     *  '1_4', '60P', 'UNKNOWN'. B14.10's DHIS2 categoryOptionCombo
     *  codes derive from these, not the human display labels. */
    public static function slug(?int $ageYears): string
    {
        if ($ageYears === null) {
            return 'UNKNOWN';
        }
        foreach (self::bands() as [$lo, $hi]) {
            if ($ageYears >= $lo && ($hi === null || $ageYears <= $hi)) {
                return $hi === null ? "{$lo}P" : "{$lo}_{$hi}";
            }
        }

        return 'UNKNOWN';
    }

    /** The band label an age-in-years falls into. */
    public static function label(?int $ageYears): string
    {
        if ($ageYears === null) {
            return self::UNKNOWN;
        }
        foreach (self::bands() as [$lo, $hi]) {
            if ($ageYears >= $lo && ($hi === null || $ageYears <= $hi)) {
                return self::bandLabel([$lo, $hi]);
            }
        }

        return self::UNKNOWN;
    }

    /** @return array<int, array{0:int, 1:?int}> */
    protected static function bands(): array
    {
        return config('clinic.report_age_bands', [[0, 0], [1, 4], [5, 14], [15, 24], [25, 49], [50, 59], [60, null]]);
    }

    protected static function bandLabel(array $band): string
    {
        [$lo, $hi] = $band;

        return match (true) {
            $hi === null => "{$lo}+",
            $lo === $hi => $lo === 0 ? 'Under 1' : (string) $lo,
            default => "{$lo}–{$hi}",
        };
    }
}
