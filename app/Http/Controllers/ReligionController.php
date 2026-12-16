<?php

namespace App\Http\Controllers;

use App\Models\Religion;

/** A4.5 — Religion master (common fields only). Shared CRUD lives in
 *  MasterController. */
class ReligionController extends MasterController
{
    protected function modelClass(): string
    {
        return Religion::class;
    }

    protected function component(): string
    {
        return 'Religion';
    }

    protected function routeBase(): string
    {
        return 'masters.religion';
    }

    protected function pageKey(): string
    {
        return 'A4.5';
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
            'singular' => 'Religion',
            'title' => 'Religion',
            'description' => 'Patient religions for demographics and hospital-service statistics.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
