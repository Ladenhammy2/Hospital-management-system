<?php

namespace App\Http\Controllers;

use App\Models\StockAdjustmentReason;

/** A8.22 — Adjustment Reasons: the master vocabulary for non-clinical
 *  stock movements (I-5). `requires_approval` turns a posting into a
 *  two-person flow — the movement stores `approved_by`, which must be a
 *  different user than the poster (Z-4). */
class StockAdjustmentReasonController extends MasterController
{
    protected function modelClass(): string
    {
        return StockAdjustmentReason::class;
    }

    protected function component(): string
    {
        return 'StockAdjustmentReasons';
    }

    protected function routeBase(): string
    {
        return 'masters.stock-adjustment-reasons';
    }

    protected function pageKey(): string
    {
        return 'A8.22';
    }

    protected function extraKeys(): array
    {
        return ['requires_approval'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'requires_approval' => ['boolean'],
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Adjustment reason',
            'title' => 'Stock Adjustment Reasons',
            'description' => 'Why stock was adjusted, written off or corrected. Reasons flagged "requires approval" need a second user to co-sign the movement.',
            'columns' => [
                ['key' => 'requires_approval', 'header' => 'Needs approval', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'requires_approval', 'label' => 'Requires second-person approval', 'type' => 'checkbox',
                    'hint' => 'Movements with this reason are only valid when approved_by a different user (Z-4)', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, description, display_order, active, requires_approval, facilities',
        ];
    }
}
