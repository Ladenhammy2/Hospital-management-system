<?php

namespace App\Http\Controllers;

use App\Models\Frequency;

/** A8.9 — Frequencies master: how often a dose is taken (OD, BID,
 *  TDS, PRN…). `times_per_day` makes quantity math possible.
 *  Shared CRUD lives in MasterController. */
class FrequencyController extends MasterController
{
    protected function modelClass(): string
    {
        return Frequency::class;
    }

    protected function component(): string
    {
        return 'Frequencies';
    }

    protected function routeBase(): string
    {
        return 'masters.frequencies';
    }

    protected function pageKey(): string
    {
        return 'A8.9';
    }

    protected function extraKeys(): array
    {
        return ['times_per_day'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['times_per_day' => ['nullable', 'integer', 'min:0', 'max:24']];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $tpd = trim((string) ($row['times_per_day'] ?? ''));

        return ['times_per_day' => $tpd === '' ? null : (int) $tpd];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Frequency',
            'title' => 'Frequencies',
            'description' => 'How often a dose is taken — OD, BID, TDS, PRN.',
            'columns' => [
                ['key' => 'times_per_day', 'header' => 'Times/day'],
            ],
            'fields' => [
                ['name' => 'times_per_day', 'label' => 'Times per day', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Leave empty for PRN / unscheduled'],
            ],
            'importColumns' => 'code, name, description, display_order, active, times_per_day, facilities',
        ];
    }
}
