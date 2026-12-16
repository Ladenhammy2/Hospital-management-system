<?php

namespace App\Http\Controllers;

use App\Models\BloodGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A4.4 — Blood group master incl. the receive/donate compatibility
 *  matrix (self-referencing blood_group_links). Shared CRUD lives in
 *  MasterController. */
class BloodGroupController extends MasterController
{
    protected function modelClass(): string
    {
        return BloodGroup::class;
    }

    protected function component(): string
    {
        return 'BloodGroups';
    }

    protected function routeBase(): string
    {
        return 'masters.blood-groups';
    }

    protected function pageKey(): string
    {
        return 'A4.4';
    }

    protected function extraKeys(): array
    {
        return ['abo_group', 'rh_factor'];
    }

    protected function exceptKeys(): array
    {
        return ['facility_ids', 'receive_from_ids', 'donate_to_ids'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $groupExists = Rule::exists('blood_groups', 'id');
        if ($companyId) {
            $groupExists->where('company_id', $companyId);
        }

        return [
            'abo_group' => ['required', Rule::in(['A', 'B', 'AB', 'O'])],
            'rh_factor' => ['required', Rule::in(['Positive', 'Negative'])],
            'receive_from_ids' => ['array'],
            'receive_from_ids.*' => ['integer', $groupExists],
            'donate_to_ids' => ['array'],
            'donate_to_ids.*' => ['integer', $groupExists],
        ];
    }

    protected function afterSave(Model $model, array $data): void
    {
        $model->receiveFrom()->sync($data['receive_from_ids'] ?? []);
        $model->donateTo()->sync($data['donate_to_ids'] ?? []);
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'receive_from' => $model->receiveFrom()->pluck('name')->all(),
            'donate_to' => $model->donateTo()->pluck('name')->all(),
        ];
    }

    protected function props(): array
    {
        return [
            'bloodGroupOptions' => BloodGroup::query()->where('active', true)
                ->orderBy('display_order')->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'receiveFrom:id,name', 'donateTo:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        $receiveFrom = $model->receiveFrom->whereNull('deleted_at');
        $donateTo = $model->donateTo->whereNull('deleted_at');

        return [
            'receive_from_ids' => $receiveFrom->pluck('id')->all(),
            'donate_to_ids' => $donateTo->pluck('id')->all(),
            'receive_from' => $receiveFrom->pluck('name')->implode(', '),
            'donate_to' => $donateTo->pluck('name')->implode(', '),
        ];
    }

    protected function exportColumns(): array
    {
        return ['receive_from', 'donate_to'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'receive_from' => $model->receiveFrom->pluck('name')->implode(';'),
            'donate_to' => $model->donateTo->pluck('name')->implode(';'),
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $names = BloodGroup::query()->pluck('id', 'name');

        $resolve = function (string $column) use ($row, $names, &$errors) {
            $ids = [];
            foreach (array_filter(array_map('trim', explode(';', (string) ($row[$column] ?? '')))) as $name) {
                if (! isset($names[$name])) {
                    $errors[] = "Unknown blood group “{$name}” in {$column}.";
                } else {
                    $ids[] = $names[$name];
                }
            }

            return $ids;
        };

        return [
            'abo_group' => trim((string) ($row['abo_group'] ?? '')) ?: null,
            'rh_factor' => trim((string) ($row['rh_factor'] ?? '')) ?: null,
            'receive_from_ids' => $resolve('receive_from'),
            'donate_to_ids' => $resolve('donate_to'),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Blood group',
            'title' => 'Blood Group',
            'description' => 'ABO and Rh groups with the receive-from / donate-to compatibility matrix used as blood-bank reference.',
            'columns' => [
                ['key' => 'abo_group', 'header' => 'ABO'],
                ['key' => 'rh_factor', 'header' => 'Rh'],
                ['key' => 'receive_from', 'header' => 'Receives from'],
                ['key' => 'donate_to', 'header' => 'Donates to'],
            ],
            'fields' => [
                ['name' => 'abo_group', 'label' => 'ABO group', 'type' => 'select', 'required' => true,
                    'options' => [['id' => 'A', 'name' => 'A'], ['id' => 'B', 'name' => 'B'], ['id' => 'AB', 'name' => 'AB'], ['id' => 'O', 'name' => 'O']],
                    'span' => 'half'],
                ['name' => 'rh_factor', 'label' => 'Rh factor', 'type' => 'select', 'required' => true,
                    'options' => [['id' => 'Positive', 'name' => 'Positive'], ['id' => 'Negative', 'name' => 'Negative']],
                    'span' => 'half'],
                ['name' => 'receive_from_ids', 'label' => 'Can receive from', 'type' => 'multiselect',
                    'optionsKey' => 'bloodGroupOptions', 'hint' => 'Compatible donor groups', 'span' => 'full'],
                ['name' => 'donate_to_ids', 'label' => 'Can donate to', 'type' => 'multiselect',
                    'optionsKey' => 'bloodGroupOptions', 'hint' => 'Compatible recipient groups', 'span' => 'full'],
            ],
            'importColumns' => 'code, name, description, display_order, active, abo_group, rh_factor, receive_from, donate_to, facilities',
        ];
    }
}
