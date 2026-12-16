<?php

namespace App\Http\Controllers;

use App\Models\EthnicGroup;
use App\Models\Location;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A4.9 — Ethnic group / tribe master; parent_id nests a clan under
 *  its tribe, region_id links the area of origin. Shared CRUD lives
 *  in MasterController. */
class EthnicGroupController extends MasterController
{
    protected function modelClass(): string
    {
        return EthnicGroup::class;
    }

    protected function component(): string
    {
        return 'EthnicGroups';
    }

    protected function routeBase(): string
    {
        return 'masters.ethnic-groups';
    }

    protected function pageKey(): string
    {
        return 'A4.9';
    }

    protected function extraKeys(): array
    {
        return ['parent_id', 'region_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $groupExists = Rule::exists('ethnic_groups', 'id');
        $regionExists = Rule::exists('locations', 'id');
        if ($companyId) {
            $groupExists->where('company_id', $companyId);
            $regionExists->where('company_id', $companyId);
        }

        return [
            'parent_id' => ['nullable', 'integer', $groupExists, Rule::notIn(array_filter([$ignoreId]))],
            'region_id' => ['nullable', 'integer', $regionExists],
        ];
    }

    protected function props(): array
    {
        return [
            'ethnicGroupOptions' => EthnicGroup::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'regionOptions' => Location::query()->where('active', true)
                ->orderBy('level')->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'parent:id,name', 'region:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'parent' => $model->parent?->name,
            'region' => $model->region?->name,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $resolve = function (string $column, string $model, ?string $label = null) use ($row, &$errors) {
            $name = trim((string) ($row[$column] ?? ''));
            if ($name === '') {
                return null;
            }
            $found = $model::query()->where('name', $name)->first();
            if (! $found) {
                $errors[] = "Unknown ".($label ?? $column)." “{$name}”.";
            }

            return $found?->id;
        };

        return [
            'parent_id' => $resolve('parent', EthnicGroup::class, 'parent group'),
            'region_id' => $resolve('region', Location::class, 'region'),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Ethnic group',
            'title' => 'Ethnic Group / Tribe',
            'description' => 'Ethnic or tribal groups for demographics — clans can sit under a parent tribe. Optional at registration where sensitive.',
            'columns' => [
                ['key' => 'parent', 'header' => 'Parent group'],
                ['key' => 'region', 'header' => 'Region'],
            ],
            'fields' => [
                ['name' => 'parent_id', 'label' => 'Parent group', 'type' => 'select',
                    'optionsKey' => 'ethnicGroupOptions', 'hint' => 'Set for a clan under a tribe', 'span' => 'half'],
                ['name' => 'region_id', 'label' => 'Region', 'type' => 'select',
                    'optionsKey' => 'regionOptions', 'hint' => 'Area of origin', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, parent, region, description, display_order, active, facilities',
        ];
    }
}
