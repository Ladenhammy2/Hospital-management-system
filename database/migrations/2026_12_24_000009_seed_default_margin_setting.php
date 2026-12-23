<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seed the company-wide drug margin fallback — products and patient
 * categories with no margin of their own suggest the A8.24 price at
 * cost × 1.50. Idempotent like 000021 (updateOrInsert).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->updateOrInsert(
            ['company_id' => null, 'key' => 'finance.default_margin_percent'],
            [
                'value' => '50',
                'type' => 'decimal',
                'module' => 'finance',
                'description' => 'Fallback drug markup % over cost — suggests A8.24 prices when a product and category carry no margin.',
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('settings')->whereNull('company_id')
            ->where('key', 'finance.default_margin_percent')->delete();
    }
};
