<?php

namespace App\Http\Controllers;

use App\Models\FiscalPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** A9.14 — Fiscal years & periods master. Locked periods refuse posting (F-7). */
class FiscalPeriodController extends MasterController
{
    protected function modelClass(): string
    {
        return FiscalPeriod::class;
    }

    protected function component(): string
    {
        return 'FiscalPeriods';
    }

    protected function routeBase(): string
    {
        return 'masters.fiscal-periods';
    }

    protected function pageKey(): string
    {
        return 'A9.14';
    }

    protected function extraKeys(): array
    {
        return ['starts_at', 'ends_at', 'status'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'status' => ['required', 'string', Rule::in(FiscalPeriod::STATUSES)],
        ];
    }

    protected function props(): array
    {
        return [
            'statusOptions' => [
                ['id' => 'open', 'name' => 'Open (Accepts postings)'],
                ['id' => 'closed', 'name' => 'Closed (Locked — F-7)'],
            ],
        ];
    }

    protected function afterSave(Model $model, array $data): void
    {
        if ($model->status === 'closed' && ! $model->closed_at) {
            $model->forceFill([
                'closed_at' => now(),
                'closed_by' => Auth::id(),
            ])->save();
        } elseif ($model->status === 'open' && $model->closed_at) {
            $model->forceFill([
                'closed_at' => null,
                'closed_by' => null,
            ])->save();
        }
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'starts_at_label' => $model->starts_at?->toDateString(),
            'ends_at_label' => $model->ends_at?->toDateString(),
            'status_label' => ucfirst($model->status),
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'starts_at' => $model->starts_at?->toDateString(),
            'ends_at' => $model->ends_at?->toDateString(),
            'status' => $model->status,
        ];
    }

    protected function exportColumns(): array
    {
        return ['starts_at', 'ends_at', 'status'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'starts_at' => $model->starts_at?->toDateString(),
            'ends_at' => $model->ends_at?->toDateString(),
            'status' => $model->status,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Fiscal period',
            'title' => 'Fiscal Years / Periods',
            'description' => 'A9.14 — Define fiscal calendars and periods. Closing a period locks it so no operational or journal entries can be backdated into it (F-7).',
            'columns' => [
                ['key' => 'code', 'header' => 'Period Code'],
                ['key' => 'name', 'header' => 'Period Name'],
                ['key' => 'starts_at_label', 'header' => 'Starts'],
                ['key' => 'ends_at_label', 'header' => 'Ends'],
                ['key' => 'status_label', 'header' => 'Status'],
            ],
            'fields' => [
                ['name' => 'starts_at', 'label' => 'Start Date', 'type' => 'date', 'span' => 'half', 'required' => true],
                ['name' => 'ends_at', 'label' => 'End Date', 'type' => 'date', 'span' => 'half', 'required' => true],
                ['name' => 'status', 'label' => 'Period Status', 'type' => 'select',
                    'optionsKey' => 'statusOptions', 'span' => 'full', 'required' => true],
            ],
            'importColumns' => 'code, name, starts_at, ends_at, status, description, display_order, active',
        ];
    }
}
