<?php

namespace App\Http\Controllers;

use App\Models\Holiday;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.8 — Holidays calendar: company holidays by date that schedules
 *  and appointment availability respect. Shared CRUD lives in
 *  MasterController. Served under /hr inside the HRM dropdown. */
class HolidayController extends MasterController
{
    protected function modelClass(): string
    {
        return Holiday::class;
    }

    protected function component(): string
    {
        return 'Holidays';
    }

    protected function routeBase(): string
    {
        return 'hr.holidays';
    }

    protected function pageKey(): string
    {
        return 'A3.8';
    }

    protected function extraKeys(): array
    {
        return ['date', 'recurs_yearly', 'colour'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'recurs_yearly' => ['boolean'],
            'colour' => ['nullable', 'string', Rule::in(Holiday::COLOURS)],
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'date_label' => $model->dateLabel(),
            // Overrides the raw Carbon (which serializes as a shifted UTC
            // ISO string) so the edit form prefills 'Y-m-d'.
            'date' => $model->date?->toDateString(),
        ];
    }

    /** Same normalisation for the audit diff — 'Y-m-d', not UTC ISO. */
    protected function audited(Model $model): array
    {
        return array_merge(parent::audited($model), [
            'date' => $model->date?->toDateString(),
        ]);
    }

    protected function auditExtras(Model $model): array
    {
        return ['date_label' => $model->dateLabel()];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return [
            'date' => trim((string) ($row['date'] ?? '')) ?: null,
            'recurs_yearly' => in_array(
                strtolower(trim((string) ($row['recurs_yearly'] ?? '0'))),
                ['1', 'yes', 'true'], true
            ),
            'colour' => strtolower(trim((string) ($row['colour'] ?? ''))) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Holiday',
            'title' => 'Holidays Calendar',
            'description' => 'Company holidays by date. Doctor schedules and appointment availability respect them — booking a slot on a holiday warns or blocks.',
            'columns' => [
                ['key' => 'date_label', 'header' => 'Date'],
                ['key' => 'recurs_yearly', 'header' => 'Every year', 'type' => 'boolean'],
                ['key' => 'colour', 'header' => 'Colour', 'type' => 'colour'],
            ],
            'fields' => [
                ['name' => 'date', 'label' => 'Date', 'type' => 'date', 'required' => true,
                    'span' => 'half',
                    'hint' => 'The day the holiday falls on'],
                ['name' => 'recurs_yearly', 'label' => 'Repeats every year', 'type' => 'checkbox',
                    'span' => 'half',
                    'hint' => 'Fixed dates like Christmas or national holidays'],
                ['name' => 'colour', 'label' => 'Calendar colour', 'type' => 'select',
                    'options' => [
                        ['id' => 'gray', 'name' => 'Gray'],
                        ['id' => 'blue', 'name' => 'Blue'],
                        ['id' => 'green', 'name' => 'Green'],
                        ['id' => 'amber', 'name' => 'Amber'],
                        ['id' => 'red', 'name' => 'Red'],
                        ['id' => 'purple', 'name' => 'Purple'],
                    ],
                    'span' => 'half',
                    'hint' => 'Marker colour on calendars and schedules'],
            ],
            'importColumns' => 'code, name, date, recurs_yearly, colour, description, display_order, active, facilities',
        ];
    }
}
