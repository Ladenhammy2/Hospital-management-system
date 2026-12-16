<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\Room;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A2.4 — Room / consultation-room master: the physical bookable
 *  space under a clinic. Shared CRUD lives in MasterController. */
class RoomController extends MasterController
{
    protected function modelClass(): string
    {
        return Room::class;
    }

    protected function component(): string
    {
        return 'Rooms';
    }

    protected function routeBase(): string
    {
        return 'masters.rooms';
    }

    protected function pageKey(): string
    {
        return 'A2.4';
    }

    protected function extraKeys(): array
    {
        return ['clinic_id', 'room_type', 'location'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $clinicExists = Rule::exists('clinics', 'id');
        if ($companyId) {
            $clinicExists->where('company_id', $companyId);
        }

        return [
            'clinic_id' => ['required', 'integer', $clinicExists],
            'room_type' => ['required', Rule::in(Room::TYPES)],
            'location' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function props(): array
    {
        return [
            'clinicOptions' => Clinic::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'clinic:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['clinic_name' => $model->clinic?->name];
    }

    protected function auditExtras(Model $model): array
    {
        return ['clinic' => $model->clinic()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['clinic'];
    }

    protected function exportExtras(Model $model): array
    {
        return ['clinic' => $model->clinic?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $clinicId = null;
        $clinicName = trim((string) ($row['clinic'] ?? ''));

        if ($clinicName === '') {
            $errors[] = 'Clinic is required.';
        } else {
            $clinic = Clinic::query()->where('name', $clinicName)->first();
            if (! $clinic) {
                $errors[] = "Unknown clinic “{$clinicName}”.";
            } else {
                $clinicId = $clinic->id;
            }
        }

        return [
            'clinic_id' => $clinicId,
            'room_type' => strtolower(trim((string) ($row['room_type'] ?? ''))) ?: null,
            'location' => trim((string) ($row['location'] ?? '')) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Room',
            'title' => 'Rooms / Consultation Rooms',
            'description' => 'Physical rooms under a clinic — appointments allocate against these. The room type lets scheduling restrict what can be booked where.',
            'columns' => [
                ['key' => 'clinic_name', 'header' => 'Clinic'],
                ['key' => 'room_type', 'header' => 'Type', 'type' => 'level'],
                ['key' => 'location', 'header' => 'Location'],
            ],
            'fields' => [
                ['name' => 'clinic_id', 'label' => 'Clinic', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'clinicOptions', 'span' => 'half',
                    'hint' => 'The clinic this room belongs to'],
                ['name' => 'room_type', 'label' => 'Room type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'consultation', 'name' => 'Consultation'],
                        ['id' => 'examination', 'name' => 'Examination'],
                        ['id' => 'procedure', 'name' => 'Procedure'],
                        ['id' => 'treatment', 'name' => 'Treatment'],
                    ],
                    'span' => 'half'],
                ['name' => 'location', 'label' => 'Location', 'type' => 'text',
                    'placeholder' => 'e.g. Room 204, 2nd floor', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, clinic, room_type, location, description, display_order, active, facilities',
        ];
    }
}
