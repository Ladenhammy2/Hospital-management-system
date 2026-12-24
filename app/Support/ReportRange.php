<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/** Shared report date-window resolution — every report accepts `from`/`to`
 *  query params, defaults to month-to-date, rejects inverted ranges, and
 *  clamps the span so no report scans unbounded history. Extracted from
 *  ConsumptionReportService::range() so all B14 reports share semantics. */
class ReportRange
{
    /** The widest window a single report may span. */
    public const MAX_DAYS = 366;

    /** @return array{0: string, 1: string} [from, to] as Y-m-d */
    public static function resolve(?string $from, ?string $to): array
    {
        $from = $from ?: now()->startOfMonth()->toDateString();
        $to = $to ?: now()->toDateString();
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'Start date must be on or before the end date.']);
        }
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'The report window may not exceed '.self::MAX_DAYS.' days.']);
        }

        return [$from, $to];
    }
}
