<?php

namespace App\Http\Controllers;

use App\Models\ItemCategory;
use App\Models\ItemSubcategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A8.2 — Item Sub-categories master: second-level grouping under an
 *  item category (A8.1). Shared CRUD lives in MasterController. */
class ItemSubcategoryController extends MasterController
{
    protected function modelClass(): string
    {
        return ItemSubcategory::class;
    }

    protected function component(): string
    {
        return 'ItemSubcategories';
    }

    protected function routeBase(): string
    {
        return 'masters.item-subcategories';
    }

    protected function pageKey(): string
    {
        return 'A8.2';
    }

    protected function extraKeys(): array
    {
        return ['item_category_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'item_category_id' => ['nullable', 'integer',
                Rule::exists('item_categories', 'id')->where('company_id', $companyId)],
        ];
    }

    protected function props(): array
    {
        return [
            'categoryOptions' => ItemCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'category:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['category' => $model->category?->name];
    }

    protected function auditExtras(Model $model): array
    {
        return ['category' => $model->category()->first()?->name];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Item sub-category',
            'title' => 'Item Sub-categories',
            'description' => 'Second-level grouping under an item category — tablets under medicines, sutures under consumables.',
            'columns' => [
                ['key' => 'category', 'header' => 'Category'],
            ],
            'fields' => [
                ['name' => 'item_category_id', 'label' => 'Parent category', 'type' => 'select',
                    'optionsKey' => 'categoryOptions', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, category, description, display_order, active, facilities',
        ];
    }

    /** CSV import resolves the parent category by name. */
    protected function importExtras(array $row, array &$errors): array
    {
        $name = trim((string) ($row['category'] ?? ''));
        $catId = null;
        if ($name !== '') {
            $catId = ItemCategory::where('name', $name)->value('id');
            if (! $catId) {
                $errors[] = "Unknown category “{$name}”.";
            }
        }

        return ['item_category_id' => $catId];
    }
}
