<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A1.6 — seed the general/regional/finance settings the Settings
 * page manages. company_id NULL = global defaults; existing rows
 * are left untouched (idempotent).
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = [
            // Regional defaults — feed the shared `settings` prop & formatters.
            ['general.currency', 'KES', 'string', 'general', 'ISO 4217 currency code used for new records.'],
            ['general.currency_symbol', 'KSh', 'string', 'general', 'Symbol shown beside money values.'],
            ['general.currency_decimals', '2', 'integer', 'general', 'Decimal precision for money values.'],
            ['general.language', 'en', 'string', 'general', 'Default UI language for new users.'],
            ['general.timezone', 'Africa/Nairobi', 'string', 'general', 'Facility time zone for display.'],
            ['general.date_format', 'd/m/Y', 'string', 'general', 'Date display format (PHP tokens).'],
            ['general.datetime_format', 'd/m/Y H:i', 'string', 'general', 'Date-time display format (PHP tokens).'],
            // Finance
            ['finance.year_start', date('Y').'-01-01', 'date', 'finance', 'Financial year start used by billing and reports.'],
        ];

        foreach ($rows as [$key, $value, $type, $module, $description]) {
            DB::table('settings')->updateOrInsert(
                ['company_id' => null, 'key' => $key],
                [
                    'value' => $value,
                    'type' => $type,
                    'module' => $module,
                    'description' => $description,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereNull('company_id')->whereIn('key', [
            'general.currency', 'general.currency_symbol', 'general.currency_decimals',
            'general.language', 'general.timezone', 'general.date_format',
            'general.datetime_format', 'finance.year_start',
        ])->delete();
    }
};
