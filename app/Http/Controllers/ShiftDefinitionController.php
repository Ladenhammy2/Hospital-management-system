<?php

namespace App\Http\Controllers;

use App\Models\ShiftDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.6 — Shift definition master: named time templates reused by
 *  doctor schedules and rosters. Shared CRUD lives in
 *  MasterController. Served under /hr inside the HRM dropdown. */
class ShiftDefinitionController extends MasterController
{
    protected function modelClass(): string
    {
        return ShiftDefinition::class;
    }

    protected function component(): string
    {
        return 'ShiftDefinitions';
    }

    protected function routeBase(): string
    {
        return 'hr.shift-definitions';
    }

    protected function pageKey(): string
    {
        return 'A3.6';
    }

    protected function extraKeys(): array
    {
        return ['start_time', 'end_time', 'break_minutes', 'colour'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'colour' => ['nullable', 'string', Rule::in(ShiftDefinition::COLOURS)],
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'time_range' => $model->timeRange(),
            'working' => $model->workingLabel(),
            'overnight' => $model->crossesMidnight(),
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return [
            'start_time' => substr(trim((string) ($row['start_time'] ?? '')), 0, 5) ?: null,
            'end_time' => substr(trim((string) ($row['end_time'] ?? '')), 0, 5) ?: null,
            'break_minutes' => trim((string) ($row['break_minutes'] ?? '')) !== ''
                ? (int) $row['break_minutes'] : null,
            'colour' => strtolower(trim((string) ($row['colour'] ?? ''))) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Shift definition',
            'title' => 'Shift Definitions',
            'description' => 'Named shift templates — Morning 08:00–14:00, Night 22:00–06:00 — that doctor schedules and rosters reuse instead of re-entering times. A window ending at or before its start is treated as overnight.',
            'columns' => [
                ['key' => 'time_range', 'header' => 'Window'],
                ['key' => 'working', 'header' => 'Paid time'],
                ['key' => 'break_minutes', 'header' => 'Break (min)'],
                ['key' => 'overnight', 'header' => 'Overnight', 'type' => 'boolean'],
                ['key' => 'colour', 'header' => 'Colour', 'type' => 'colour'],
            ],
            'fields' => [
                ['name' => 'start_time', 'label' => 'Starts at', 'type' => 'time', 'required' => true,
                    'span' => 'half',
                    'hint' => 'Shift clock-in time'],
                ['name' => 'end_time', 'label' => 'Ends at', 'type' => 'time', 'required' => true,
                    'span' => 'half',
                    'hint' => 'At or before the start = overnight shift'],
                ['name' => 'break_minutes', 'label' => 'Break (minutes)', 'type' => 'number',
                    'span' => 'half',
                    'hint' => 'Unpaid break deducted from paid time'],
                ['name' => 'colour', 'label' => 'Roster colour', 'type' => 'select',
                    'options' => [
                        ['id' => 'gray', 'name' => 'Gray'],
                        ['id' => 'blue', 'name' => 'Blue'],
                        ['id' => 'green', 'name' => 'Green'],
                        ['id' => 'amber', 'name' => 'Amber'],
                        ['id' => 'red', 'name' => 'Red'],
                        ['id' => 'purple', 'name' => 'Purple'],
                    ],
                    'span' => 'half',
                    'hint' => 'Badge colour when this shift shows on rosters'],
            ],
            'importColumns' => 'code, name, start_time, end_time, break_minutes, colour, description, display_order, active, facilities',
        ];
    }
}
