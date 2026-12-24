<?php

namespace App\Http\Controllers;

use App\Models\Vaccine;
use Illuminate\Database\Eloquent\Model;

/** A5.13 — Immunisation / Vaccine catalogue: antigens and their
 *  course schedules (doses in course × minimum interval between
 *  them) which drive the B5.15 vaccination card's dose cells and
 *  next-due dates. Shared CRUD lives in MasterController. */
class VaccineController extends MasterController
{
    protected function modelClass(): string
    {
        return Vaccine::class;
    }

    protected function component(): string
    {
        return 'Vaccines';
    }

    protected function routeBase(): string
    {
        return 'masters.vaccines';
    }

    protected function pageKey(): string
    {
        return 'A5.13';
    }

    protected function extraKeys(): array
    {
        return ['doses_in_schedule', 'min_interval_days', 'target_group', 'route', 'site'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'doses_in_schedule' => ['required', 'integer', 'min:1', 'max:10'],
            'min_interval_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'target_group' => ['nullable', 'string', 'max:60'],
            'route' => ['nullable', 'string', 'max:30'],
            'site' => ['nullable', 'string', 'max:60'],
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Vaccine',
            'title' => 'Immunisation / Vaccine Catalogue',
            'description' => 'Antigens and their course schedules — doses in course and the minimum interval between them drive the vaccination card (B5.15).',
            'columns' => [
                ['key' => 'schedule', 'header' => 'Schedule'],
                ['key' => 'target_group', 'header' => 'Target'],
                ['key' => 'route', 'header' => 'Route'],
            ],
            'fields' => [
                ['name' => 'doses_in_schedule', 'label' => 'Doses in course', 'type' => 'number', 'required' => true,
                    'hint' => 'e.g. 3 for Pentavalent, 1 for BCG', 'span' => 'half'],
                ['name' => 'min_interval_days', 'label' => 'Min interval (days)', 'type' => 'number',
                    'hint' => 'Between doses — drives next-due dates', 'span' => 'half'],
                ['name' => 'target_group', 'label' => 'Target group', 'type' => 'text',
                    'hint' => '0–5y, pregnancy, adult…', 'span' => 'half'],
                ['name' => 'route', 'label' => 'Route', 'type' => 'text',
                    'hint' => 'IM / oral / SC / ID', 'span' => 'half'],
                ['name' => 'site', 'label' => 'Default site', 'type' => 'text',
                    'hint' => 'left deltoid, anterolateral thigh…', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, description, display_order, active, doses_in_schedule, min_interval_days, target_group, route, site, facilities',
        ];
    }

    /** Display-only composite for the Schedule column. */
    protected function rowLabels(Model $model): array
    {
        $doses = $model->doses_in_schedule ?? 1;
        $interval = $model->min_interval_days ? " · {$model->min_interval_days}d apart" : '';

        return [
            'schedule' => $doses.($doses === 1 ? ' dose' : ' doses').$interval,
        ];
    }
}
