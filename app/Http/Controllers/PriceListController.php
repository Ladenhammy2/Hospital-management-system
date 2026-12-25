<?php

namespace App\Http\Controllers;

use App\Models\PriceList;
use Illuminate\Database\Eloquent\Model;

/** A9.3 — Price Lists: the named tariffs patient categories and
 *  sponsors point at via `default_price_list_id`. The list registry is
 *  the master; actual price resolution runs through
 *  `service_item_prices`/`drug_prices` today (ChargeService::priceFor)
 *  — tariff line items per list are a later expansion. */
class PriceListController extends MasterController
{
    protected function modelClass(): string
    {
        return PriceList::class;
    }

    protected function component(): string
    {
        return 'PriceLists';
    }

    protected function routeBase(): string
    {
        return 'masters.price-lists';
    }

    protected function pageKey(): string
    {
        return 'A9.3';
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
        return ['patientCategories', 'sponsors'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['references' => ($model->patient_categories_count ?? 0) + ($model->sponsors_count ?? 0)];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Price list',
            'title' => 'Price Lists',
            'description' => 'Named tariffs — standard, staff, corporate, charity. Patient categories and sponsors default to one; a list referenced by either can only be deactivated.',
            'columns' => [
                ['key' => 'references', 'header' => 'Used by'],
            ],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
