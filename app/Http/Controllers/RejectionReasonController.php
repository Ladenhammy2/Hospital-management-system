<?php

namespace App\Http\Controllers;

use App\Models\RejectionReason;

/** A6.16 — Specimen Rejection Reasons: B6.4's required vocabulary
 *  (hemolysed, clotted, insufficient volume, wrong container…) —
 *  the audited answer for why a draw is repeated. */
class RejectionReasonController extends MasterController
{
    protected function modelClass(): string
    {
        return RejectionReason::class;
    }

    protected function component(): string
    {
        return 'RejectionReasons';
    }

    protected function routeBase(): string
    {
        return 'masters.rejection-reasons';
    }

    protected function pageKey(): string
    {
        return 'A6.16';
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
            'singular' => 'Rejection reason',
            'title' => 'Specimen Rejection Reasons',
            'description' => 'Why a collected specimen is refused — required when the lab rejects a sample.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
