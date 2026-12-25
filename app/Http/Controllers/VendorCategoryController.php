<?php

namespace App\Http\Controllers;

use App\Models\VendorCategory;

/** A10.7 — Vendor categories master: groupings over suppliers
 *  (pharmaceuticals, equipment, consumables…). Shared CRUD lives in
 *  MasterController. */
class VendorCategoryController extends MasterController
{
    protected function modelClass(): string
    {
        return VendorCategory::class;
    }

    protected function component(): string
    {
        return 'VendorCategories';
    }

    protected function routeBase(): string
    {
        return 'masters.vendor-categories';
    }

    protected function pageKey(): string
    {
        return 'A10.7';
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
            'singular' => 'Vendor category',
            'title' => 'Vendor Categories',
            'description' => 'Supplier groupings — pharmaceuticals, equipment, consumables — feeding procurement filters and spend reports.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
