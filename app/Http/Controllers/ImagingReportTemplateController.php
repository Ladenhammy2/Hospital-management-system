<?php

namespace App\Http\Controllers;

use App\Models\ImagingModality;
use App\Models\ImagingReportTemplate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A7.4 — Report Templates: dictation boilerplate per section.
 *  Optionally bound to a modality so a chest X-ray template only
 *  offers itself where it fits; modality-free rows are the generic
 *  set. Reports copy the text — no FK back — so editing a template
 *  never rewrites a signed report (C-5 safe by construction).
 *  Shared CRUD lives in MasterController. */
class ImagingReportTemplateController extends MasterController
{
    protected function modelClass(): string
    {
        return ImagingReportTemplate::class;
    }

    protected function component(): string
    {
        return 'ImagingReportTemplates';
    }

    protected function routeBase(): string
    {
        return 'masters.imaging-report-templates';
    }

    protected function pageKey(): string
    {
        return 'A7.4';
    }

    protected function extraKeys(): array
    {
        return ['imaging_modality_id', 'technique_template', 'findings_template', 'impression_template'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'imaging_modality_id' => ['nullable', 'integer',
                Rule::exists('imaging_modalities', 'id')->where('company_id', $companyId)],
            'technique_template' => ['nullable', 'string', 'max:10000'],
            'findings_template' => ['nullable', 'string', 'max:10000'],
            'impression_template' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'modality:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['modality' => $model->modality?->name ?? 'Any'];
    }

    protected function props(): array
    {
        return [
            'modalityOptions' => ImagingModality::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Report template',
            'title' => 'Imaging Report Templates',
            'description' => 'Dictation boilerplate per report section — modality-bound or generic; the desk copies it into the draft.',
            'columns' => [
                ['key' => 'modality', 'header' => 'Modality'],
                ['key' => 'findings_template', 'header' => 'Findings boilerplate'],
            ],
            'fields' => [
                ['name' => 'imaging_modality_id', 'label' => 'Modality', 'type' => 'select',
                    'optionsKey' => 'modalityOptions', 'span' => 'half',
                    'hint' => 'Empty = offered on every study'],
                ['name' => 'technique_template', 'label' => 'Technique template', 'type' => 'textarea',
                    'span' => 'full', 'hint' => 'Views, contrast, dose — copied into the draft'],
                ['name' => 'findings_template', 'label' => 'Findings template', 'type' => 'textarea',
                    'span' => 'full'],
                ['name' => 'impression_template', 'label' => 'Impression template', 'type' => 'textarea',
                    'span' => 'full'],
            ],
            'importColumns' => 'code, name, description, display_order, active, imaging_modality_id, facilities',
        ];
    }
}
