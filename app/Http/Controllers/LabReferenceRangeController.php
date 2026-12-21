<?php

namespace App\Http\Controllers;

use App\Models\Gender;
use App\Models\LabReferenceRange;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A6.5 — Reference Ranges: C-4's flagging rules per parameter × test
 *  × sex × age band. A row with no test is the parameter's default
 *  wherever it appears; a test-specific row overrides it (fasting vs
 *  random glucose). critical_low/high are A6.17's thresholds — the
 *  B6.8 alert fires on them.
 *
 *  Safety-critical master (M-6): every change is audited old/new; the
 *  second-person approval for range edits lands with the approvals
 *  workflow. */
class LabReferenceRangeController extends MasterController
{
    protected function modelClass(): string
    {
        return LabReferenceRange::class;
    }

    protected function component(): string
    {
        return 'ReferenceRanges';
    }

    protected function routeBase(): string
    {
        return 'masters.reference-ranges';
    }

    protected function pageKey(): string
    {
        return 'A6.5';
    }

    protected function extraKeys(): array
    {
        return [
            'lab_test_parameter_id', 'lab_test_id', 'gender_id',
            'age_min_days', 'age_max_days',
            'low', 'high', 'critical_low', 'critical_high', 'text_range',
        ];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'lab_test_parameter_id' => ['required', 'integer',
                Rule::exists('lab_test_parameters', 'id')->where('company_id', $companyId)],
            'lab_test_id' => ['nullable', 'integer',
                Rule::exists('lab_tests', 'id')->where('company_id', $companyId)],
            'gender_id' => ['nullable', 'integer',
                Rule::exists('genders', 'id')->where('company_id', $companyId)],
            'age_min_days' => ['nullable', 'integer', 'min:0', 'max:54750'],
            'age_max_days' => ['nullable', 'integer', 'min:0', 'max:54750', 'gte:age_min_days'],
            // One-sided bands are valid (HDL ≥ 1.0, cholesterol ≤ 5.2) —
            // no cross-field lte/gte: a null bound must stay legal.
            'low' => ['nullable', 'numeric', 'min:-999999', 'max:999999'],
            'high' => ['nullable', 'numeric', 'min:-999999', 'max:999999'],
            'critical_low' => ['nullable', 'numeric', 'min:-999999', 'max:999999'],
            'critical_high' => ['nullable', 'numeric', 'min:-999999', 'max:999999'],
            'text_range' => ['nullable', 'string', 'max:200'],
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'parameter:id,name,unit_of_measure_id', 'parameter.unit:id,name', 'labTest:id,name', 'gender:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'parameter' => $model->parameter?->name,
            'lab_test' => $model->labTest?->name ?? '— all tests',
            'sex' => $model->gender?->name ?? 'Any',
            'age_band' => $this->ageBand($model),
            'range_label' => $model->label(),
        ];
    }

    private function ageBand(LabReferenceRange $m): string
    {
        if ($m->age_min_days === null && $m->age_max_days === null) {
            return 'Any age';
        }
        $fmt = fn (?int $d) => $d === null ? '∞' : ($d >= 365 ? round($d / 365, 1).'y' : "{$d}d");

        return $fmt($m->age_min_days).' – '.$fmt($m->age_max_days);
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'parameter' => $model->parameter?->name,
            'lab_test' => $model->labTest?->name,
            'gender' => $model->gender?->name,
            'range' => $model->label(),
        ];
    }

    protected function props(): array
    {
        return [
            'parameterOptions' => LabTestParameter::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'labTestOptions' => LabTest::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'genderOptions' => Gender::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Reference range',
            'title' => 'Reference Ranges & Critical Limits',
            'description' => 'Flagging rules per parameter × test × sex × age — results outside band flag, outside critical bounds alert.',
            'columns' => [
                ['key' => 'parameter', 'header' => 'Parameter'],
                ['key' => 'lab_test', 'header' => 'Test'],
                ['key' => 'sex', 'header' => 'Sex'],
                ['key' => 'age_band', 'header' => 'Age'],
                ['key' => 'range_label', 'header' => 'Range'],
            ],
            'fields' => [
                ['name' => 'lab_test_parameter_id', 'label' => 'Parameter', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'parameterOptions', 'span' => 'half'],
                ['name' => 'lab_test_id', 'label' => 'Test (optional)', 'type' => 'select',
                    'optionsKey' => 'labTestOptions', 'span' => 'half',
                    'hint' => 'Blank = the parameter default everywhere; set = override for this test only'],
                ['name' => 'gender_id', 'label' => 'Sex', 'type' => 'select',
                    'optionsKey' => 'genderOptions', 'span' => 'half',
                    'hint' => 'Blank = any sex'],
                ['name' => 'text_range', 'label' => 'Text range', 'type' => 'text', 'span' => 'half',
                    'hint' => 'Qualitative display instead of numbers (e.g. "Negative")'],
                ['name' => 'age_min_days', 'label' => 'Age from (days)', 'type' => 'number', 'span' => 'half'],
                ['name' => 'age_max_days', 'label' => 'Age to (days)', 'type' => 'number', 'span' => 'half'],
                ['name' => 'low', 'label' => 'Normal low', 'type' => 'number', 'span' => 'half'],
                ['name' => 'high', 'label' => 'Normal high', 'type' => 'number', 'span' => 'half'],
                ['name' => 'critical_low', 'label' => 'Critical low', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Value at/below fires the B6.8 alert'],
                ['name' => 'critical_high', 'label' => 'Critical high', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Value at/above fires the B6.8 alert'],
            ],
            'importColumns' => 'code, name, description, display_order, active, age_min_days, age_max_days, low, high, critical_low, critical_high, text_range, facilities',
        ];
    }
}
