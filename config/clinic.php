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
];
