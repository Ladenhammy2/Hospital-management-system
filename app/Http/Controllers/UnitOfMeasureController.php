<?php

namespace App\Http\Controllers;

use App\Models\UnitOfMeasure;

/** A6.6 — Units of Measure: the display suffix on result values
 *  (g/dL, mmol/L, x10^9/L). Zero-extra thin master. */
class UnitOfMeasureController extends MasterController
{
    protected function modelClass(): string
    {
        return UnitOfMeasure::class;
    }

    protected function component(): string
    {
        return 'UnitsOfMeasure';
    }

    protected function routeBase(): string
    {
        return 'masters.units-of-measure';
    }

    protected function pageKey(): string
    {
        return 'A6.6';
    }

    protected function extraKeys(): array
    {
        return [];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Unit of measure',
            'title' => 'Units of Measure',
            'description' => 'Result units — the name prints beside each value (e.g. g/dL, mmol/L, x10^9/L).',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
