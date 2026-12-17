<?php

namespace App\Http\Controllers;

use App\Models\Allergen;
use App\Models\DosageForm;
use App\Models\Drug;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A8.3 — Drug / Medicine Catalogue: what B5.6 prescribes against.
 *  The allergen links drive the C-2 prescribing check; `controlled`
 *  carries the C-8 flag, `pregnancy_caution` the pregnancy check.
 *  Shared CRUD lives in MasterController. */
class DrugController extends MasterController
{
    protected function modelClass(): string
    {
        return Drug::class;
    }

    protected function component(): string
    {
        return 'Drugs';
    }

    protected function routeBase(): string
    {
        return 'masters.drugs';
    }

    protected function pageKey(): string
    {
        return 'A8.3';
    }

    protected function extraKeys(): array
    {
        return ['dosage_form_id', 'strength', 'controlled', 'pregnancy_caution'];
    }

    protected function exceptKeys(): array
    {
        return ['facility_ids', 'allergen_ids'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'dosage_form_id' => ['nullable', 'integer',
                Rule::exists('dosage_forms', 'id')->where('company_id', $companyId)],
            'strength' => ['nullable', 'string', 'max:60'],
            'controlled' => ['boolean'],
            'pregnancy_caution' => ['boolean'],
            'allergen_ids' => ['array'],
            'allergen_ids.*' => ['integer',
                Rule::exists('allergens', 'id')->where('company_id', $companyId)],
        ];
    }

    protected function afterSave(Model $model, array $data): void
    {
        $model->allergens()->sync($data['allergen_ids'] ?? []);
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'dosageForm:id,name', 'allergens:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'dosage_form' => $model->dosageForm?->name,
            'allergens' => $model->allergens->pluck('name')->implode(', '),
            'allergen_ids' => $model->allergens->pluck('id')->all(),
        ];
    }

    protected function props(): array
    {
        return [
            'dosageFormOptions' => DosageForm::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'allergenOptions' => Allergen::query()->where('active', true)
                ->where('category', 'drug')->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Drug',
            'title' => 'Drug / Medicine Catalogue',
            'description' => 'Medicines prescribable on a prescription — allergen links drive the safety check.',
            'columns' => [
                ['key' => 'strength', 'header' => 'Strength'],
                ['key' => 'dosage_form', 'header' => 'Form'],
                ['key' => 'controlled', 'header' => 'Controlled', 'type' => 'boolean'],
                ['key' => 'allergens', 'header' => 'Triggers allergy'],
            ],
            'fields' => [
                ['name' => 'strength', 'label' => 'Strength', 'type' => 'text', 'span' => 'half',
                    'hint' => 'e.g. 500mg, 250mg/5ml'],
                ['name' => 'dosage_form_id', 'label' => 'Dosage form', 'type' => 'select',
                    'optionsKey' => 'dosageFormOptions', 'span' => 'half'],
                ['name' => 'controlled', 'label' => 'Controlled / restricted drug', 'type' => 'checkbox',
                    'hint' => 'Register entry + second signature at dispensing'],
                ['name' => 'pregnancy_caution', 'label' => 'Caution in pregnancy', 'type' => 'checkbox'],
                ['name' => 'allergen_ids', 'label' => 'Allergens this drug can trigger', 'type' => 'multiselect',
                    'optionsKey' => 'allergenOptions',
                    'hint' => 'Prescribing it to an allergic patient demands an override'],
            ],
            'importColumns' => 'code, name, description, display_order, active, strength, controlled, pregnancy_caution, facilities',
        ];
    }
}
