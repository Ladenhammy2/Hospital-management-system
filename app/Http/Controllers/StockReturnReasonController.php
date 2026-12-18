<?php

namespace App\Http\Controllers;

use App\Models\StockReturnReason;

/** A8.23 — Return Reasons: why medication came back from a patient
 *  (I-5). `restock` decides the movement type: allowed → `return_in`
 *  back to the batch; otherwise → `return_writeoff` (destroyed). */
class StockReturnReasonController extends MasterController
{
    protected function modelClass(): string
    {
        return StockReturnReason::class;
    }

    protected function component(): string
    {
        return 'StockReturnReasons';
    }

    protected function routeBase(): string
    {
        return 'masters.stock-return-reasons';
    }

    protected function pageKey(): string
    {
        return 'A8.23';
    }

    protected function extraKeys(): array
    {
        return ['restock'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'restock' => ['boolean'],
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Return reason',
            'title' => 'Stock Return Reasons',
            'description' => 'Why a dispensed item came back. Reasons flagged "restock" return stock to the batch; the rest write it off.',
            'columns' => [
                ['key' => 'restock', 'header' => 'Can re-shelf', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'restock', 'label' => 'Stock may be returned to shelf', 'type' => 'checkbox',
                    'hint' => 'Unchecked reasons always write the returned quantity off', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, description, display_order, active, restock, facilities',
        ];
    }
}
