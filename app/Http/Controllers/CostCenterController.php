<?php

namespace App\Http\Controllers;

use App\Models\CostCenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A2.7 — Cost center master: the GL rollup departments post to.
 *  Shared CRUD lives in MasterController. */
class CostCenterController extends MasterController
{
    protected function modelClass(): string
    {
        return CostCenter::class;
    }

    protected function component(): string
    {
        return 'CostCenters';
    }

    protected function routeBase(): string
    {
        return 'masters.cost-centers';
    }

    protected function pageKey(): string
    {
        return 'A2.7';
    }

    protected function extraKeys(): array
    {
        return ['parent_id', 'gl_code'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $parentExists = Rule::exists('cost_centers', 'id');
        if ($companyId) {
            $parentExists->where('company_id', $companyId);
        }

        return [
            'parent_id' => array_filter(['nullable', 'integer', $parentExists,
                $ignoreId ? Rule::notIn([$ignoreId]) : null]),
            'gl_code' => ['nullable', 'string', 'max:30'],
        ];
    }

    protected function props(): array
    {
        return [
            'costCenterOptions' => CostCenter::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'parent:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['children', 'departments'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'parent_name' => $model->parent?->name,
            'departments_count' => $model->departments_count,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return ['parent' => $model->parent()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['parent'];
    }

    protected function exportExtras(Model $model): array
    {
        return ['parent' => $model->parent?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $parentId = null;
        $parentName = trim((string) ($row['parent'] ?? ''));

        if ($parentName !== '') {
            $parent = CostCenter::query()->where('name', $parentName)->first();
            if (! $parent) {
                $errors[] = "Unknown parent cost center “{$parentName}”.";
            } else {
                $parentId = $parent->id;
            }
        }

        return [
            'parent_id' => $parentId,
            'gl_code' => trim((string) ($row['gl_code'] ?? '')) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Cost center',
            'title' => 'Cost Centers',
            'description' => 'General-ledger rollups that departmental charges post to. Parent grouping rolls figures up; the GL code maps to the ledger account.',
            'columns' => [
                ['key' => 'parent_name', 'header' => 'Parent'],
                ['key' => 'gl_code', 'header' => 'GL code'],
                ['key' => 'departments_count', 'header' => 'Departments'],
            ],
            'fields' => [
                ['name' => 'parent_id', 'label' => 'Parent cost center', 'type' => 'select',
                    'optionsKey' => 'costCenterOptions', 'span' => 'half',
                    'hint' => 'Optional rollup grouping'],
                ['name' => 'gl_code', 'label' => 'GL account code', 'type' => 'text',
                    'placeholder' => 'e.g. 5100-MED', 'span' => 'half',
                    'hint' => 'Ledger account postings map to'],
            ],
            'importColumns' => 'code, name, parent, gl_code, description, display_order, active, facilities',
        ];
    }
}
