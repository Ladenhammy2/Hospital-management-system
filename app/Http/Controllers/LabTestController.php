<?php

namespace App\Http\Controllers;

use App\Models\LabSection;
use App\Models\LabTest;
use App\Models\SpecimenContainer;
use App\Models\SpecimenType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A6.1 — Lab Test Catalogue: what B5.7 orders against. Section routes
 *  the order to the right lab bench (S-3 scope); specimen tells
 *  phlebotomy what to draw; price seeds the F-3 charge. Shared CRUD
 *  lives in MasterController. */
class LabTestController extends MasterController
{
    protected function modelClass(): string
    {
        return LabTest::class;
    }

    protected function component(): string
    {
        return 'LabTests';
    }

    protected function routeBase(): string
    {
        return 'masters.lab-tests';
    }

    protected function pageKey(): string
    {
        return 'A6.1';
    }

    protected function extraKeys(): array
    {
        return ['lab_section_id', 'specimen_type_id', 'turnaround_hours', 'fasting_required', 'price', 'restricted', 'consent_required', 'default_container_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'lab_section_id' => ['nullable', 'integer',
                Rule::exists('lab_sections', 'id')->where('company_id', $companyId)],
            'specimen_type_id' => ['nullable', 'integer',
                Rule::exists('specimen_types', 'id')->where('company_id', $companyId)],
            'turnaround_hours' => ['nullable', 'integer', 'min:0', 'max:8760'],
            'fasting_required' => ['boolean'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'restricted' => ['boolean'],
            'consent_required' => ['boolean'],
            'default_container_id' => ['nullable', 'integer',
                Rule::exists('specimen_containers', 'id')->where('company_id', $companyId)],
        ];
    }

    /** A6.3 — panels are orderable catalogue rows but their editor is
     *  the component map (LabPanelController) — parameters/specimen
     *  fields don't apply, so they stay out of this list. */
    protected function indexQuery(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('is_panel', false);
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'section:id,name', 'specimenType:id,name', 'defaultContainer:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'lab_section' => $model->section?->name,
            'specimen_type' => $model->specimenType?->name,
            'default_container' => $model->defaultContainer?->name,
            'turnaround' => $model->turnaround_hours !== null ? "{$model->turnaround_hours}h" : null,
        ];
    }

    protected function props(): array
    {
        return [
            'sectionOptions' => LabSection::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'specimenOptions' => SpecimenType::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'containerOptions' => SpecimenContainer::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Lab test',
            'title' => 'Lab Test Catalogue',
            'description' => 'Tests orderable on a lab requisition — section routes the order; specimen drives collection.',
            'columns' => [
                ['key' => 'lab_section', 'header' => 'Section'],
                ['key' => 'specimen_type', 'header' => 'Specimen'],
                ['key' => 'default_container', 'header' => 'Container'],
                ['key' => 'turnaround', 'header' => 'TAT'],
                ['key' => 'fasting_required', 'header' => 'Fasting', 'type' => 'boolean'],
                ['key' => 'price', 'header' => 'Price', 'type' => 'money'],
                ['key' => 'restricted', 'header' => 'Restricted', 'type' => 'boolean'],
                ['key' => 'consent_required', 'header' => 'Consent', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'lab_section_id', 'label' => 'Lab section', 'type' => 'select',
                    'optionsKey' => 'sectionOptions', 'span' => 'half',
                    'hint' => 'Routes the order to the right lab bench'],
                ['name' => 'specimen_type_id', 'label' => 'Specimen type', 'type' => 'select',
                    'optionsKey' => 'specimenOptions', 'span' => 'half'],
                ['name' => 'default_container_id', 'label' => 'Default container', 'type' => 'select',
                    'optionsKey' => 'containerOptions', 'span' => 'half',
                    'hint' => 'The tube the collection slip prints'],
                ['name' => 'turnaround_hours', 'label' => 'Turnaround (hours)', 'type' => 'number', 'span' => 'half'],
                ['name' => 'price', 'label' => 'List price', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Seeds the invoice line when the order bills'],
                ['name' => 'fasting_required', 'label' => 'Fasting required', 'type' => 'checkbox',
                    'hint' => 'Shown to the patient on the collection slip'],
                ['name' => 'restricted', 'label' => 'Restricted class', 'type' => 'checkbox',
                    'hint' => 'S-8 sensitive result (HIV/STI…) — hidden from SMS, previews and shared screens'],
                ['name' => 'consent_required', 'label' => 'Consent required', 'type' => 'checkbox',
                    'hint' => 'C-11 — the order must record the patient\u2019s consent flag'],
            ],
            'importColumns' => 'code, name, description, display_order, active, turnaround_hours, fasting_required, price, restricted, consent_required, facilities',
        ];
    }
}
