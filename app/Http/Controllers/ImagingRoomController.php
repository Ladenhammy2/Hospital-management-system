<?php

namespace App\Http\Controllers;

use App\Models\ImagingModality;
use App\Models\ImagingRoom;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A7.6 — Imaging Equipment / Rooms: the bookable procedure rooms.
 *  `imaging_modality_id` binds a room to a modality (blank = shared
 *  room hosting any study); schedule() refuses slot overlaps per
 *  room (B7.2). Shared CRUD in MasterController. */
class ImagingRoomController extends MasterController
{
    protected function modelClass(): string
    {
        return ImagingRoom::class;
    }

    protected function component(): string
    {
        return 'ImagingRooms';
    }

    protected function routeBase(): string
    {
        return 'masters.imaging-rooms';
    }

    protected function pageKey(): string
    {
        return 'A7.6';
    }

    protected function extraKeys(): array
    {
        return ['imaging_modality_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $modExists = Rule::exists('imaging_modalities', 'id');
        if ($companyId) {
            $modExists->where('company_id', $companyId);
        }

        return ['imaging_modality_id' => ['nullable', 'integer', $modExists]];
    }

    protected function props(): array
    {
        return [
            'modalityOptions' => ImagingModality::query()->where('active', true)
                ->orderBy('display_order')->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'modality:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['modality_name' => $model->modality?->name];
    }

    protected function auditExtras(Model $model): array
    {
        return ['modality' => $model->modality()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['modality'];
    }

    protected function exportExtras(Model $model): array
    {
        return ['modality' => $model->modality?->name];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Room',
            'title' => 'Imaging Equipment / Rooms',
            'description' => 'Bookable procedure rooms — the desk picks one at schedule time; a modality-bound room only hosts its modality.',
            'columns' => [
                ['key' => 'modality_name', 'header' => 'Modality'],
            ],
            'fields' => [
                ['name' => 'imaging_modality_id', 'label' => 'Modality', 'type' => 'select',
                    'optionsKey' => 'modalityOptions',
                    'hint' => 'Leave blank for a shared room hosting any study'],
            ],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
