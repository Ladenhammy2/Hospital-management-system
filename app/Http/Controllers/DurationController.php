<?php

namespace App\Http\Controllers;

use App\Models\Duration;
use Illuminate\Database\Eloquent\Model;

/** A8.11 — Durations master: course-length presets the Rx composer
 *  offers; picking one fills duration_days. Shared CRUD lives in
 *  MasterController. */
class DurationController extends MasterController
{
    protected function modelClass(): string
    {
        return Duration::class;
    }

    protected function component(): string
    {
        return 'Durations';
    }

    protected function routeBase(): string
    {
        return 'masters.durations';
    }

    protected function pageKey(): string
    {
        return 'A8.11';
    }

    protected function extraKeys(): array
    {
        return ['days'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['days' => ['required', 'integer', 'min:1', 'max:365']];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Duration',
            'title' => 'Durations',
            'description' => 'Course-length presets — "7 days", "1 month". The picked row fills the day count on the script.',
            'columns' => [
                ['key' => 'days', 'header' => 'Days'],
            ],
            'fields' => [
                ['name' => 'days', 'label' => 'Days', 'type' => 'number', 'min' => 1, 'max' => 365,
                    'required' => true, 'span' => 'half',
                    'hint' => 'The day count this preset writes on the prescription'],
            ],
            'importColumns' => 'code, name, days, description, display_order, active, facilities',
        ];
    }

    /** CSV import carries the day count straight through. */
    protected function importExtras(array $row, array &$errors): array
    {
        $days = (int) ($row['days'] ?? 0);
        if ($days < 1) {
            $errors[] = 'Every duration row needs days ≥ 1.';
        }

        return ['days' => $days];
    }

    protected function auditExtras(Model $model): array
    {
        return ['days' => $model->days];
    }
}
