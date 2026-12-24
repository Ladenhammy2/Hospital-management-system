<?php

return [
    /*
    |--------------------------------------------------------------------------
    | System-wide defaults
    |--------------------------------------------------------------------------
    | Every page, formatter and shared component must use these defaults
    | for currency, decimal precision, timezone and date formats.
    */

    'currency' => env('APP_CURRENCY', 'KES'),
    'currency_symbol' => env('APP_CURRENCY_SYMBOL', 'KSh'),
    'decimal_precision' => (int) env('APP_DECIMAL_PRECISION', 2),

    'timezone' => env('APP_TIMEZONE', 'Africa/Nairobi'),
    'date_format' => env('APP_DATE_FORMAT', 'd/m/Y'),
    'datetime_format' => env('APP_DATETIME_FORMAT', 'd/m/Y H:i'),
    'time_format' => env('APP_TIME_FORMAT', 'H:i'),

    /*
    |--------------------------------------------------------------------------
    | Reporting
    |--------------------------------------------------------------------------
    | Age bands every demographic/morbidity report groups into, as
    | [low, high] inclusive pairs (high null = open-ended). Standard MoH
    | OPD return bands; retune per facility via REPORT_AGE_BANDS.
    */
    'report_age_bands' => json_decode(
        env('REPORT_AGE_BANDS', '[[0,0],[1,4],[5,14],[15,24],[25,49],[50,59],[60,null]]'),
        true
    ),
];
