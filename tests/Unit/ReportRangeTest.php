<?php

namespace Tests\Unit;

use App\Support\ReportRange;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** ReportRange — the shared report date-window resolver every B14 report
 *  uses: MTD default, inverted ranges rejected, span clamped to MAX_DAYS. */
class ReportRangeTest extends TestCase
{
    public function test_null_params_default_to_month_to_date(): void
    {
        [$from, $to] = ReportRange::resolve(null, null);

        $this->assertSame(now()->startOfMonth()->toDateString(), $from);
        $this->assertSame(now()->toDateString(), $to);
    }

    public function test_missing_end_defaults_to_today(): void
    {
        $tenDaysAgo = now()->subDays(10)->toDateString();
        [$from, $to] = ReportRange::resolve($tenDaysAgo, null);

        $this->assertSame($tenDaysAgo, $from);
        $this->assertSame(now()->toDateString(), $to);
    }

    public function test_same_day_window_is_valid(): void
    {
        [$from, $to] = ReportRange::resolve('2025-03-15', '2025-03-15');

        $this->assertSame(['2025-03-15', '2025-03-15'], [$from, $to]);
    }

    public function test_inverted_range_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        ReportRange::resolve('2025-06-30', '2025-06-01');
    }

    public function test_window_wider_than_max_days_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        ReportRange::resolve('2024-01-01', '2025-12-31');
    }

    public function test_max_days_window_is_allowed(): void
    {
        [$from, $to] = ReportRange::resolve('2025-01-01', '2025-12-31');

        $this->assertSame(['2025-01-01', '2025-12-31'], [$from, $to]);
    }
}
