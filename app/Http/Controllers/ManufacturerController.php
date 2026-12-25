<?php

namespace App\Http\Controllers;

use App\Models\Manufacturer;

/** A8.13 — Manufacturers master: the maker behind a drug brand.
 *  Shared CRUD lives in MasterController. */
class ManufacturerController extends MasterController
{
    protected function modelClass(): string
    {
        return Manufacturer::class;
    }

    protected function component(): string
    {
        return 'Manufacturers';
    }

    protected function routeBase(): string
    {
        return 'masters.manufacturers';
    }

    protected function pageKey(): string
    {
        return 'A8.13';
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
            'singular' => 'Manufacturer',
            'title' => 'Manufacturers',
            'description' => 'The maker behind each drug brand — feeds the drug form and supplier-invoice detail.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
