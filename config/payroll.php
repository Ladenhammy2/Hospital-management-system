<?php

return [
    /*
    |--------------------------------------------------------------------------
    | B13.4 — Payroll computation parameters
    |--------------------------------------------------------------------------
    |
    | Statutory deduction parameters for the payroll engine. Defaults follow
    | Kenyan payroll practice; every figure is env-overridable so finance can
    | react to legislative changes without a deploy.
    |
    */

    // Denominator for unpaid-absence proration and the salaried hourly
    // equivalent used for overtime.
    'working_days_per_month' => (float) env('PAYROLL_WORKING_DAYS', 26),
    'standard_hours_per_day' => (float) env('PAYROLL_HOURS_PER_DAY', 8),

    'overtime' => [
        'multiplier' => (float) env('PAYROLL_OT_MULTIPLIER', 1.5),
    ],

    // NSSF Act 2013 — employee share: 6% of pensionable gross, capped at
    // the upper earnings limit.
    'nssf' => [
        'employee_rate' => (float) env('PAYROLL_NSSF_RATE', 0.06),
        'upper_earnings_limit' => (float) env('PAYROLL_NSSF_UEL', 72000),
    ],

    // SHIF (replaced NHIF): 2.75% of gross, floor amount.
    'shif' => [
        'rate' => (float) env('PAYROLL_SHIF_RATE', 0.0275),
        'minimum' => (float) env('PAYROLL_SHIF_MIN', 300),
    ],

    // Affordable Housing Levy — employee share.
    'housing_levy' => [
        'rate' => (float) env('PAYROLL_HOUSING_LEVY_RATE', 0.015),
    ],

    // Monthly PAYE bands (taxable = gross − NSSF employee share) less
    // monthly personal relief. `up_to` null = open-ended top band.
    'paye' => [
        'personal_relief' => (float) env('PAYROLL_PERSONAL_RELIEF', 2400),
        'bands' => [
            ['up_to' => 24000, 'rate' => 0.10],
            ['up_to' => 32333, 'rate' => 0.25],
            ['up_to' => 500000, 'rate' => 0.30],
            ['up_to' => 800000, 'rate' => 0.325],
            ['up_to' => null, 'rate' => 0.35],
        ],
    ],
];
