<?php

namespace App\Http\Controllers;

use App\Models\StorageCondition;

/** A8.19 — Storage Conditions master: cold chain, room temp,
 *  protect-from-light… Shared CRUD lives in MasterController. */
class StorageConditionController extends MasterController
{
    protected function modelClass(): string
    {
        return StorageCondition::class;
    }

    protected function component(): string
    {
        return 'StorageConditions';
    }

    protected function routeBase(): string
    {
        return 'masters.storage-conditions';
    }

    protected function pageKey(): string
    {
        return 'A8.19';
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
            'singular' => 'Storage condition',
            'title' => 'Storage Conditions',
            'description' => 'How a drug must be kept — cold chain 2–8 °C, room temperature, protect from light.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
