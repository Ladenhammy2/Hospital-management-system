<?php

namespace App\Http\Controllers;

use App\Models\VitalSignType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A5.9 — Vital Sign Types master: which measurements the clinic
 *  captures at triage and how each is entered (number / bp pair /
 *  text) plus the normal range used to flag abnormal readings.
 *  Shared CRUD lives in MasterController. */
class VitalSignTypeController extends MasterController
{
    protected function modelClass(): string
    {
        return VitalSignType::class;
    }

    protected function component(): string
    {
        return 'VitalSignTypes';
    }

    protected function routeBase(): string
    {
        return 'masters.vital-sign-types';
    }

    protected function pageKey(): string
    {
        return 'A5.9';
    }

    protected function extraKeys(): array
    {
        return ['unit', 'value_kind', 'normal_min', 'normal_max'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'unit' => ['nullable', 'string', 'max:20'],
            'value_kind' => ['required', Rule::in(VitalSignType::VALUE_KINDS)],
            'normal_min' => ['nullable', 'numeric'],
            'normal_max' => ['nullable', 'numeric', 'gte:normal_min'],
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Vital sign type',
            'title' => 'Vital Sign Types',
            'description' => 'Measurements captured at triage — unit, input kind and the normal range used to flag abnormal readings.',
            'columns' => [
                ['key' => 'unit', 'header' => 'Unit'],
                ['key' => 'value_kind', 'header' => 'Input'],
                ['key' => 'normal_range', 'header' => 'Normal range'],
            ],
            'fields' => [
                ['name' => 'unit', 'label' => 'Unit', 'type' => 'text',
                    'hint' => 'mmHg, bpm, °C, kg…', 'span' => 'half'],
                ['name' => 'value_kind', 'label' => 'Input kind', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'number', 'name' => 'Number (single value)'],
                        ['id' => 'bp', 'name' => 'BP pair (systolic / diastolic)'],
                        ['id' => 'text', 'name' => 'Text'],
                    ], 'span' => 'half'],
                ['name' => 'normal_min', 'label' => 'Normal min', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Optional — flags readings below this'],
                ['name' => 'normal_max', 'label' => 'Normal max', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Optional — flags readings above this'],
            ],
            'importColumns' => 'code, name, description, display_order, active, unit, value_kind, normal_min, normal_max, facilities',
        ];
    }

    /** Display-only composite for the Normal range column. */
    protected function rowLabels(Model $model): array
    {
        return [
            'normal_range' => $model->normal_min !== null || $model->normal_max !== null
                ? trim(($model->normal_min ?? '–').' – '.($model->normal_max ?? '–')).($model->unit ? " {$model->unit}" : '')
                : '—',
        ];
    }
}
