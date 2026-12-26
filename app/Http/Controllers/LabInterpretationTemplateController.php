<?php

namespace App\Http\Controllers;

use App\Models\LabInterpretationTemplate;
use App\Models\LabSection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A6.15 — interpretation templates: conclusion boilerplate per lab
 *  section (or generic). Result entry copies `body` into
 *  `lab_results.notes` — a snapshot, never a FK, so editing a
 *  template can't rewrite a verified result (C-5 safe).
 *  Shared CRUD lives in MasterController. */
class LabInterpretationTemplateController extends MasterController
{
    protected function modelClass(): string
    {
        return LabInterpretationTemplate::class;
    }

    protected function component(): string
    {
        return 'LabInterpretationTemplates';
    }

    protected function routeBase(): string
    {
        return 'masters.lab-interpretation-templates';
    }

    protected function pageKey(): string
    {
        return 'A6.15';
    }

    protected function extraKeys(): array
    {
        return ['lab_section_id', 'body'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'lab_section_id' => ['nullable', 'integer',
                Rule::exists('lab_sections', 'id')->where('company_id', $companyId)],
            'body' => ['required', 'string', 'max:10000'],
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'section:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['lab_section' => $model->section?->name ?? 'Any'];
    }

    protected function props(): array
    {
        return [
            'sectionOptions' => LabSection::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Interpretation template',
            'title' => 'Result Interpretation Templates',
            'description' => 'Conclusion boilerplate per lab section — the desk copies it into the result’s interpretation note.',
            'columns' => [
                ['key' => 'lab_section', 'header' => 'Section'],
                ['key' => 'body', 'header' => 'Boilerplate'],
            ],
            'fields' => [
                ['name' => 'lab_section_id', 'label' => 'Lab section', 'type' => 'select',
                    'optionsKey' => 'sectionOptions', 'span' => 'half',
                    'hint' => 'Empty = offered on every result'],
                ['name' => 'body', 'label' => 'Interpretation boilerplate', 'type' => 'textarea',
                    'span' => 'full',
                    'hint' => 'Copied into the result’s interpretation note at entry'],
            ],
            'importColumns' => 'code, name, description, display_order, active, lab_section_id, body, facilities',
        ];
    }
}
