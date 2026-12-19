<?php

namespace App\Http\Controllers;

use App\Models\ServiceItem;
use Illuminate\Validation\Rule;

/** A9.1 — the chargeable service catalogue. Standard master CRUD plus
 *  `billing_trigger`: the ONE item per company armed to auto-bill at
 *  visit registration or consultation start (B9.2). */
class ServiceItemController extends MasterController
{
    protected function modelClass(): string
    {
        return ServiceItem::class;
    }

    protected function component(): string
    {
        return 'ServiceItems';
    }

    protected function routeBase(): string
    {
        return 'masters.service-items';
    }

    protected function pageKey(): string
    {
        return 'A9.1';
    }

    protected function extraKeys(): array
    {
        return ['billing_trigger'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $trigger = request()->input('billing_trigger');

        return [
            'billing_trigger' => [
                'nullable', Rule::in(ServiceItem::TRIGGERS),
                // One armed item per company per trigger.
                $trigger
                    ? Rule::unique('service_items', 'billing_trigger')
                        ->where('company_id', $companyId)
                        ->whereNull('deleted_at')
                        ->ignore($ignoreId)
                    : 'sometimes',
            ],
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['invoiceLines', 'prices'];
    }

    protected function rowLabels(\Illuminate\Database\Eloquent\Model $model): array
    {
        return [
            'trigger' => $model->triggerLabel(),
            'billed_lines' => $model->invoice_lines_count ?? 0,
        ];
    }

    protected function exportColumns(): array
    {
        return ['billing_trigger'];
    }

    protected function exportExtras(\Illuminate\Database\Eloquent\Model $model): array
    {
        return ['billing_trigger' => $model->billing_trigger];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $trigger = trim((string) ($row['billing_trigger'] ?? '')) ?: null;
        if ($trigger && ! in_array($trigger, ServiceItem::TRIGGERS, true)) {
            $errors[] = "Unknown billing_trigger “{$trigger}” — use registration or consult.";
        }

        return ['billing_trigger' => $trigger];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Service Item',
            'title' => 'Service Catalogue',
            'description' => 'Chargeable services — consultations, procedures, nursing, consumables. Prices live under Service Tariffs (A9.4); a billing trigger auto-bills the item at registration or consult.',
            'columns' => [
                ['key' => 'trigger', 'header' => 'Auto-billing'],
                ['key' => 'billed_lines', 'header' => 'Billed lines'],
            ],
            'fields' => [
                ['name' => 'billing_trigger', 'label' => 'Auto-bill on', 'type' => 'select',
                    'options' => [
                        ['id' => 'registration', 'name' => 'Patient registration / check-in'],
                        ['id' => 'consult', 'name' => 'Consultation start'],
                        ['id' => 'consult_checkin', 'name' => 'Consultation fee — at check-in'],
                    ],
                    'span' => 'half',
                    'hint' => 'Optional — the one item billed automatically at this event (B9.2)'],
            ],
            'importColumns' => 'code, name, billing_trigger, description, display_order, active, facilities',
        ];
    }
}
