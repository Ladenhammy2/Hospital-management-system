<?php

namespace App\Http\Controllers;

use App\Models\GenericName;

/** A8.4 — Generic Names master: the INN behind the brand
 *  (paracetamol behind Panadol). Shared CRUD lives in
 *  MasterController. */
class GenericNameController extends MasterController
{
    protected function modelClass(): string
    {
        return GenericName::class;
    }

    protected function component(): string
    {
        return 'GenericNames';
    }

    protected function routeBase(): string
    {
        return 'masters.generic-names';
    }

    protected function pageKey(): string
    {
        return 'A8.4';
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
            'singular' => 'Generic name',
            'title' => 'Generic Names',
            'description' => 'International non-proprietary names — the substance behind each brand.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
