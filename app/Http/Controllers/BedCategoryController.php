<?php

namespace App\Http\Controllers;

use App\Models\BedCategory;
use Illuminate\Database\Eloquent\Model;

/** A2.6 — Bed category / ward type master: the tariff band beds and
 *  wards bill at. Shared CRUD lives in MasterController. */
class BedCategoryController extends MasterController
{
    protected function modelClass(): string
    {
        return BedCategory::class;
    }

    protected function component(): string
    {
        return 'BedCategories';
    }

    protected function routeBase(): string
    {
        return 'masters.bed-categories';
    }

    protected function pageKey(): string
    {
        return 'A2.6';
    }

    protected function extraKeys(): array
    {
        return ['daily_rate'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'daily_rate' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return ['usage_count' => $model->usageCount()];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $rate = trim((string) ($row['daily_rate'] ?? ''));

        return [
            'daily_rate' => $rate === '' ? null : $rate,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Bed category',
            'title' => 'Bed Categories / Ward Types',
            'description' => 'Tariff bands for inpatient stays — general, private, ICU and so on. The daily rate is the default bed-day charge in the system currency.',
            'columns' => [
                ['key' => 'daily_rate', 'header' => 'Daily rate', 'type' => 'money'],
                ['key' => 'usage_count', 'header' => 'Used by'],
            ],
            'fields' => [
                ['name' => 'daily_rate', 'label' => 'Daily rate', 'type' => 'number',
                    'placeholder' => 'Default bed-day charge', 'span' => 'half',
                    'hint' => 'In the system’s default currency — price lists can override later'],
            ],
            'importColumns' => 'code, name, daily_rate, description, display_order, active, facilities',
        ];
    }
}
