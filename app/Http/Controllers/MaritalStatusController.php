<?php

namespace App\Http\Controllers;

use App\Models\MaritalStatus;

/** A4.3 — Marital status master (common fields only). Shared CRUD
 *  lives in MasterController. */
class MaritalStatusController extends MasterController
{
    protected function modelClass(): string
    {
        return MaritalStatus::class;
    }

    protected function component(): string
    {
        return 'MaritalStatus';
    }

    protected function routeBase(): string
    {
        return 'masters.marital-status';
    }

    protected function pageKey(): string
    {
        return 'A4.3';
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
            'singular' => 'Marital status',
            'title' => 'Marital Status',
            'description' => 'Patient marital statuses used at registration: Single, Married, Divorced, Widowed, Separated, Unknown.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
