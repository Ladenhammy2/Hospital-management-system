<?php

namespace App\Http\Controllers;

use App\Models\BodyRegion;
use App\Models\ImagingModality;
use App\Models\ImagingTest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A7.2 — Imaging Test / Procedure Catalogue: what B5.8 orders
 *  against. Modality carries the ionizing flag (pregnancy check);
 *  `uses_contrast` marks iodinated studies; `price` seeds the F-3
 *  charge. Shared CRUD lives in MasterController. */
class ImagingTestController extends MasterController
{
    protected function modelClass(): string
    {
        return ImagingTest::class;
    }

    protected function component(): string
    {
        return 'ImagingTests';
    }

    protected function routeBase(): string
    {
        return 'masters.imaging-tests';
    }

    protected function pageKey(): string
    {
        return 'A7.2';
    }

    protected function extraKeys(): array
    {
        return ['imaging_modality_id', 'body_region_id', 'uses_contrast', 'contrast_agent_id', 'duration_minutes', 'price'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'imaging_modality_id' => ['nullable', 'integer',
                Rule::exists('imaging_modalities', 'id')->where('company_id', $companyId)],
            'body_region_id' => ['nullable', 'integer',
                Rule::exists('body_regions', 'id')->where('company_id', $companyId)],
            'uses_contrast' => ['boolean'],
            'contrast_agent_id' => ['nullable', 'integer',
                Rule::exists('contrast_agents', 'id')->where('company_id', $companyId)->where('active', true)],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'modality:id,name', 'bodyRegion:id,name', 'contrastAgent:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'modality' => $model->modality?->name,
            'body_region' => $model->bodyRegion?->name,
            'contrast_agent' => $model->contrastAgent?->name,
            'duration' => $model->duration_minutes ? "{$model->duration_minutes} min" : null,
        ];
    }

    protected function props(): array
    {
        return [
            'modalityOptions' => ImagingModality::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'regionOptions' => BodyRegion::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'contrastAgentOptions' => \App\Models\ContrastAgent::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Imaging test',
            'title' => 'Imaging Test / Procedure Catalogue',
            'description' => 'Studies orderable on an imaging requisition — modality and contrast flags drive the safety checks.',
            'columns' => [
                ['key' => 'modality', 'header' => 'Modality'],
                ['key' => 'body_region', 'header' => 'Region'],
                ['key' => 'uses_contrast', 'header' => 'Contrast', 'type' => 'boolean'],
                ['key' => 'contrast_agent', 'header' => 'Default agent'],
                ['key' => 'duration', 'header' => 'Duration'],
                ['key' => 'price', 'header' => 'Price', 'type' => 'money'],
            ],
            'fields' => [
                ['name' => 'imaging_modality_id', 'label' => 'Modality', 'type' => 'select',
                    'optionsKey' => 'modalityOptions', 'span' => 'half',
                    'hint' => 'Ionizing modalities flag pregnant patients'],
                ['name' => 'body_region_id', 'label' => 'Body region', 'type' => 'select',
                    'optionsKey' => 'regionOptions', 'span' => 'half'],
                ['name' => 'duration_minutes', 'label' => 'Duration (minutes)', 'type' => 'number', 'span' => 'half'],
                ['name' => 'price', 'label' => 'List price', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Seeds the invoice line when the order bills'],
                ['name' => 'uses_contrast', 'label' => 'Uses contrast', 'type' => 'checkbox',
                    'hint' => 'Iodinated studies flag contrast-allergic patients'],
                ['name' => 'contrast_agent_id', 'label' => 'Default agent', 'type' => 'select',
                    'optionsKey' => 'contrastAgentOptions', 'span' => 'half',
                    'hint' => 'A7.5 — prefills the radiographer’s checklist'],
            ],
            'importColumns' => 'code, name, description, display_order, active, uses_contrast, duration_minutes, price, facilities',
        ];
    }
}
