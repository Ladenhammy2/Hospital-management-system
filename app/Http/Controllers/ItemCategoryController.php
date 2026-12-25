<?php

namespace App\Http\Controllers;

use App\Models\ItemCategory;

/** A8.1 — Item Categories master: the top-level grouping the drug
 *  form picks from. Shared CRUD lives in MasterController. */
class ItemCategoryController extends MasterController
{
    protected function modelClass(): string
    {
        return ItemCategory::class;
    }

    protected function component(): string
    {
        return 'ItemCategories';
    }

    protected function routeBase(): string
    {
        return 'masters.item-categories';
    }

    protected function pageKey(): string
    {
        return 'A8.1';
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
            'singular' => 'Item category',
            'title' => 'Item Categories',
            'description' => 'Top-level grouping for drugs and supplies — medicines, consumables, vaccines.',
            'columns' => [
                ['key' => 'usage', 'header' => 'Drugs / subs'],
            ],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }

    protected function rowLabels(\Illuminate\Database\Eloquent\Model $model): array
    {
        return ['usage' => \App\Models\Drug::where('item_category_id', $model->id)->count()
            .' drugs · '.$model->subcategories()->count().' sub-categories'];
    }
}
