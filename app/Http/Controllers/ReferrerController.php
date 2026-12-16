<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Referrer;
use App\Models\Specialty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A4.16 — Referring facilities / doctors: external entities that
 *  refer patients in. Shared CRUD lives in MasterController. */
class ReferrerController extends MasterController
{
    protected function modelClass(): string
    {
        return Referrer::class;
    }

    protected function component(): string
    {
        return 'ReferringFacilities';
    }

    protected function routeBase(): string
    {
        return 'masters.referring-facilities';
    }

    protected function pageKey(): string
    {
        return 'A4.16';
    }

    protected function extraKeys(): array
    {
        return [
            'type', 'facility_level', 'location_id', 'phone', 'email',
            'contact_person', 'moh_code', 'specialty_id', 'parent_id',
        ];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $locExists = Rule::exists('locations', 'id');
        $parentExists = Rule::exists('referrers', 'id');
        $specialtyExists = Rule::exists('specialties', 'id');
        if ($companyId) {
            $locExists->where('company_id', $companyId);
            $parentExists->where('company_id', $companyId);
            $specialtyExists->where('company_id', $companyId);
        }

        return [
            'type' => ['required', Rule::in(Referrer::TYPES)],
            'facility_level' => [
                Rule::requiredIf(fn () => request('type') === 'facility'),
                'nullable',
                Rule::in(Referrer::FACILITY_LEVELS),
            ],
            'location_id' => ['nullable', 'integer', $locExists],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:100'],
            'contact_person' => ['nullable', 'string', 'max:100'],
            'moh_code' => ['nullable', 'string', 'max:30'],
            'specialty_id' => ['nullable', 'integer', $specialtyExists],
            'parent_id' => ['nullable', 'integer', $parentExists, Rule::notIn(array_filter([$ignoreId]))],
        ];
    }

    protected function props(): array
    {
        return [
            'locationOptions' => Location::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'facilityOptions' => Referrer::query()->where('active', true)
                ->where('type', 'facility')->orderBy('name')->get(['id', 'name']),
            'specialtyOptions' => Specialty::query()->where('active', true)
                ->level('specialty')->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'location:id,name', 'parent:id,name', 'specialtyRef:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'location' => $model->location?->name,
            'facility' => $model->parent?->name,
            'level' => $model->facility_level,
            'specialty' => $model->specialtyRef?->name ?? $model->specialty,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return ['specialty' => $model->specialtyRef()->first()?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $locationId = null;
        $locationName = trim((string) ($row['location'] ?? ''));

        if ($locationName !== '') {
            $location = Location::where('name', $locationName)->first();
            if (! $location) {
                $errors[] = "Unknown location “{$locationName}”.";
            } else {
                $locationId = $location->id;
            }
        }

        $parentId = null;
        $parentName = trim((string) ($row['parent_facility'] ?? $row['facility'] ?? ''));

        if ($parentName !== '') {
            $parent = Referrer::where('name', $parentName)->where('type', 'facility')->first();
            if (! $parent) {
                $errors[] = "Unknown parent facility “{$parentName}”.";
            } else {
                $parentId = $parent->id;
            }
        }

        $text = fn (string $key) => trim((string) ($row[$key] ?? '')) ?: null;

        $specialtyId = null;
        $specialtyName = $text('specialty');
        if ($specialtyName) {
            $specialty = Specialty::where('name', $specialtyName)->first();
            if (! $specialty) {
                $errors[] = "Unknown specialty “{$specialtyName}”.";
            } else {
                $specialtyId = $specialty->id;
            }
        }

        return [
            'type' => strtolower(trim((string) ($row['type'] ?? ''))) ?: null,
            'facility_level' => ($v = $text('facility_level')) ? strtolower($v) : null,
            'location_id' => $locationId,
            'phone' => $text('phone'),
            'email' => $text('email'),
            'contact_person' => $text('contact_person'),
            'moh_code' => $text('moh_code'),
            'specialty_id' => $specialtyId,
            'parent_id' => $parentId,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Referrer',
            'title' => 'Referring Facilities / Doctors',
            'description' => 'External facilities and doctors that refer patients to this hospital.',
            'columns' => [
                ['key' => 'type', 'header' => 'Type'],
                ['key' => 'level', 'header' => 'Level'],
                ['key' => 'location', 'header' => 'Location'],
                ['key' => 'facility', 'header' => 'Facility'],
                ['key' => 'contact_person', 'header' => 'Contact'],
            ],
            'fields' => [
                ['name' => 'type', 'label' => 'Type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'facility', 'name' => 'Facility'],
                        ['id' => 'doctor', 'name' => 'Doctor'],
                    ],
                    'span' => 'half'],
                ['name' => 'facility_level', 'label' => 'Facility level', 'type' => 'select',
                    'hint' => 'Required for facilities',
                    'options' => [
                        ['id' => 'hospital', 'name' => 'Hospital'],
                        ['id' => 'health_centre', 'name' => 'Health centre'],
                        ['id' => 'clinic', 'name' => 'Clinic'],
                        ['id' => 'pharmacy', 'name' => 'Pharmacy'],
                        ['id' => 'laboratory', 'name' => 'Laboratory'],
                        ['id' => 'other', 'name' => 'Other'],
                    ],
                    'span' => 'half'],
                ['name' => 'parent_id', 'label' => 'Parent facility', 'type' => 'select',
                    'optionsKey' => 'facilityOptions', 'hint' => 'For a doctor, their facility',
                    'span' => 'half'],
                ['name' => 'location_id', 'label' => 'Location', 'type' => 'select',
                    'optionsKey' => 'locationOptions', 'span' => 'half'],
                ['name' => 'specialty_id', 'label' => 'Specialty', 'type' => 'select',
                    'optionsKey' => 'specialtyOptions',
                    'hint' => 'For doctors', 'span' => 'half'],
                ['name' => 'moh_code', 'label' => 'MoH facility code', 'type' => 'text',
                    'span' => 'half'],
                ['name' => 'phone', 'label' => 'Phone', 'type' => 'text', 'span' => 'half'],
                ['name' => 'email', 'label' => 'Email', 'type' => 'text', 'span' => 'half'],
                ['name' => 'contact_person', 'label' => 'Contact person', 'type' => 'text',
                    'span' => 'half'],
            ],
            'importColumns' => 'code, name, type, facility_level, location, parent_facility, phone, email, contact_person, moh_code, specialty, description, display_order, active, facilities',
        ];
    }
}
