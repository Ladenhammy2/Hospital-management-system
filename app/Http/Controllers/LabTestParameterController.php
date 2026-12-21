<?php

namespace App\Http\Controllers;

use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\UnitOfMeasure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A6.4 — Test Parameters & Result Fields: the analyte dictionary a
 *  result form is built from (haemoglobin, glucose, organisms…).
 *  A parameter is shared across tests through the `lab_test_ids`
 *  multi-pick — the picked order is each test's grid order. */
class LabTestParameterController extends MasterController
{
    protected function modelClass(): string
    {
        return LabTestParameter::class;
    }

    protected function component(): string
    {
        return 'TestParameters';
    }

    protected function routeBase(): string
    {
        return 'masters.test-parameters';
    }

    protected function pageKey(): string
    {
        return 'A6.4';
    }

    protected function extraKeys(): array
    {
        return ['unit_of_measure_id', 'value_type', 'options'];
    }

    protected function exceptKeys(): array
    {
        return ['facility_ids', 'lab_test_ids'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'unit_of_measure_id' => ['nullable', 'integer',
                Rule::exists('units_of_measure', 'id')->where('company_id', $companyId)],
            'value_type' => ['required', Rule::in(LabTestParameter::VALUE_TYPES)],
            'options' => ['nullable', 'string', 'max:500', 'required_if:value_type,select'],
            'lab_test_ids' => ['array'],
            'lab_test_ids.*' => ['integer',
                Rule::exists('lab_tests', 'id')->where('company_id', $companyId)],
        ];
    }

    /** Picked order = the test's grid order (pivot display_order). */
    protected function afterSave(Model $model, array $data): void
    {
        $ordered = collect($data['lab_test_ids'] ?? [])->values()
            ->mapWithKeys(fn ($id, $i) => [$id => ['display_order' => $i + 1]]);
        $model->labTests()->sync($ordered);
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'unit' => $model->unit?->name,
            'lab_tests' => $model->labTests->pluck('name')->all(),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'unit:id,name', 'labTests:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['referenceRanges'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'unit' => $model->unit?->name,
            'lab_tests' => $model->labTests->pluck('name')->implode(', '),
            'lab_test_ids' => $model->labTests->pluck('id')->all(),
            'ranges_count' => $model->reference_ranges_count,
        ];
    }

    protected function props(): array
    {
        return [
            'unitOptions' => UnitOfMeasure::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'labTestOptions' => LabTest::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Test parameter',
            'title' => 'Test Parameters & Result Fields',
            'description' => 'The analytes a result form is built from — map each to the tests that report it.',
            'columns' => [
                ['key' => 'value_type', 'header' => 'Type'],
                ['key' => 'unit', 'header' => 'Unit'],
                ['key' => 'lab_tests', 'header' => 'Tests'],
                ['key' => 'ranges_count', 'header' => 'Ranges'],
            ],
            'fields' => [
                ['name' => 'value_type', 'label' => 'Value type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'numeric', 'name' => 'Numeric'],
                        ['id' => 'text', 'name' => 'Free text'],
                        ['id' => 'select', 'name' => 'Select list'],
                    ], 'span' => 'half'],
                ['name' => 'unit_of_measure_id', 'label' => 'Unit', 'type' => 'select',
                    'optionsKey' => 'unitOptions', 'span' => 'half'],
                ['name' => 'options', 'label' => 'Select choices', 'type' => 'text', 'span' => 'full',
                    'hint' => 'For select lists only — semicolon-separated, e.g. Negative;Positive'],
                ['name' => 'lab_test_ids', 'label' => 'Reported on tests', 'type' => 'multiselect',
                    'optionsKey' => 'labTestOptions',
                    'hint' => 'The tests whose result form carries this parameter — pick order = row order'],
            ],
            'importColumns' => 'code, name, description, display_order, active, value_type, options, facilities',
        ];
    }
}
