<?php

namespace App\Http\Controllers;

use App\Models\ServiceCategory;
use Illuminate\Database\Eloquent\Model;

/** A9.2 — Service Categories: the grouping the A9.1 chargeable
 *  catalogue splits by (consultations, procedures, bed-day,
 *  consumables…). A category holding items can't be deleted. */
class ServiceCategoryController extends MasterController
{
    protected function modelClass(): string
    {
        return ServiceCategory::class;
    }

    protected function component(): string
    {
        return 'ServiceCategories';
    }

    protected function routeBase(): string
    {
        return 'masters.service-categories';
    }

    protected function pageKey(): string
    {
        return 'A9.2';
    }

    protected function extraKeys(): array
    {
        return [];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [];
    }

    protected function indexCounts(): array
    {
        return ['serviceItems'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['items' => $model->service_items_count ?? 0];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Service category',
            'title' => 'Service Categories',
            'description' => 'Groups for the chargeable service catalogue — the split billing reports and tariff pages organise by. Categorise items on the Service Catalogue page.',
            'columns' => [
                ['key' => 'items', 'header' => 'Items'],
            ],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
