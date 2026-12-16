<?php

namespace App\Http\Controllers;

use App\Models\Bed;
use App\Models\BedCategory;
use App\Models\Ward;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A2.5 — Bed master: individual beds under a ward (D-3 reserve;
 *  occupancy workflows arrive with IPD). Shared CRUD in MasterController. */
class BedController extends MasterController
{
    protected function modelClass(): string
    {
        return Bed::class;
    }

    protected function component(): string
    {
        return 'Beds';
    }

    protected function routeBase(): string
    {
        return 'masters.beds';
    }

    protected function pageKey(): string
    {
        return 'A2.5';
    }

    protected function extraKeys(): array
    {
        return ['ward_id', 'bed_category_id', 'status'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $wardExists = Rule::exists('wards', 'id');
        $catExists = Rule::exists('bed_categories', 'id');
        if ($companyId) {
            $wardExists->where('company_id', $companyId);
            $catExists->where('company_id', $companyId);
        }

        return [
            'ward_id' => ['required', 'integer', $wardExists],
            'bed_category_id' => ['nullable', 'integer', $catExists],
            'status' => ['required', Rule::in(Bed::STATUSES)],
        ];
    }

    protected function props(): array
    {
        return [
            'wardOptions' => Ward::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'bedCategoryOptions' => BedCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        // bed_category_id must ride along — effectiveCategory() reads it
        // off the ward for the inherited tariff class.
        return ['facilities:id,name', 'ward:id,name,bed_category_id', 'bedCategory:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'ward_name' => $model->ward?->name,
            // Effective tariff band: own override else the ward's default.
            'category_name' => $model->effectiveCategory()?->name,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'ward' => $model->ward()->first()?->name,
            'bed_category' => $model->bedCategory()->first()?->name,
        ];
    }

    protected function exportColumns(): array
    {
        return ['ward', 'bed_category'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'ward' => $model->ward?->name,
            'bed_category' => $model->bedCategory?->name,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $wardId = null;
        $wardName = trim((string) ($row['ward'] ?? ''));

        if ($wardName === '') {
            $errors[] = 'Ward is required.';
        } else {
            $ward = Ward::query()->where('name', $wardName)->first();
            if (! $ward) {
                $errors[] = "Unknown ward “{$wardName}”.";
            } else {
                $wardId = $ward->id;
            }
        }

        $catId = null;
        $catName = trim((string) ($row['bed_category'] ?? ''));
        if ($catName !== '') {
            $cat = BedCategory::query()->where('name', $catName)->first();
            if (! $cat) {
                $errors[] = "Unknown bed category “{$catName}”.";
            } else {
                $catId = $cat->id;
            }
        }

        return [
            'ward_id' => $wardId,
            'bed_category_id' => $catId,
            'status' => strtolower(trim((string) ($row['status'] ?? 'available'))) ?: 'available',
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Bed',
            'title' => 'Beds',
            'description' => 'Individual beds under a ward. A bed may override the ward’s tariff class; status is reserved until admissions land.',
            'columns' => [
                ['key' => 'ward_name', 'header' => 'Ward'],
                ['key' => 'category_name', 'header' => 'Tariff class'],
                ['key' => 'status', 'header' => 'Status', 'type' => 'level'],
            ],
            'fields' => [
                ['name' => 'ward_id', 'label' => 'Ward', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'wardOptions', 'span' => 'half',
                    'hint' => 'The ward this bed stands in'],
                ['name' => 'bed_category_id', 'label' => 'Tariff class override', 'type' => 'select',
                    'optionsKey' => 'bedCategoryOptions', 'span' => 'half',
                    'hint' => 'Leave blank to inherit the ward’s class'],
                ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'available', 'name' => 'Available'],
                        ['id' => 'occupied', 'name' => 'Occupied'],
                        ['id' => 'maintenance', 'name' => 'Maintenance'],
                        ['id' => 'reserved', 'name' => 'Reserved'],
                    ],
                    'span' => 'half',
                    'hint' => 'Operational flag — occupancy is managed by admissions later'],
            ],
            'importColumns' => 'code, name, ward, bed_category, status, description, display_order, active, facilities',
        ];
    }
}
