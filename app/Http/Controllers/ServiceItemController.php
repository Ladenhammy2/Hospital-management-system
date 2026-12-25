<?php

namespace App\Http\Controllers;

use App\Models\ServiceCategory;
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
        return ['billing_trigger', 'service_category_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $trigger = request()->input('billing_trigger');
        $catExists = Rule::exists('service_categories', 'id');
        if ($companyId) {
            $catExists->where('company_id', $companyId);
        }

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
            'service_category_id' => ['nullable', 'integer', $catExists],
        ];
    }

    protected function props(): array
    {
        return [
            'categoryOptions' => ServiceCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'category:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['invoiceLines', 'prices'];
    }

    protected function rowLabels(\Illuminate\Database\Eloquent\Model $model): array
    {
        return [
            'trigger' => $model->triggerLabel(),
            'category' => $model->category?->name,
            'billed_lines' => $model->invoice_lines_count ?? 0,
        ];
    }

    protected function auditExtras(\Illuminate\Database\Eloquent\Model $model): array
    {
        // Fresh query — the cached relation is stale right after the
        // FK changed in the same update() call.
        return ['category' => $model->category()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['billing_trigger', 'category'];
    }

    protected function exportExtras(\Illuminate\Database\Eloquent\Model $model): array
    {
        return [
            'billing_trigger' => $model->billing_trigger,
            'category' => $model->category?->name,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $trigger = trim((string) ($row['billing_trigger'] ?? '')) ?: null;
        if ($trigger && ! in_array($trigger, ServiceItem::TRIGGERS, true)) {
            $errors[] = "Unknown billing_trigger “{$trigger}” — use registration or consult.";
        }

        $catId = null;
        $catName = trim((string) ($row['category'] ?? ''));
        if ($catName !== '') {
            $cat = ServiceCategory::query()->where('name', $catName)->first();
            if (! $cat) {
                $errors[] = "Unknown category “{$catName}”.";
            } else {
                $catId = $cat->id;
            }
        }

        return [
            'billing_trigger' => $trigger,
            'service_category_id' => $catId,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Service Item',
            'title' => 'Service Catalogue',
            'description' => 'Chargeable services — consultations, procedures, nursing, consumables. Prices live under Service Tariffs (A9.4); a billing trigger auto-bills the item at registration or consult.',
            'columns' => [
                ['key' => 'category', 'header' => 'Category'],
                ['key' => 'trigger', 'header' => 'Auto-billing'],
                ['key' => 'billed_lines', 'header' => 'Billed lines'],
            ],
            'fields' => [
                ['name' => 'service_category_id', 'label' => 'Category', 'type' => 'select',
                    'optionsKey' => 'categoryOptions', 'span' => 'half',
                    'hint' => 'A9.2 grouping for billing reports and tariff pages'],
                ['name' => 'billing_trigger', 'label' => 'Auto-bill on', 'type' => 'select',
                    'options' => [
                        ['id' => 'registration', 'name' => 'Patient registration / check-in'],
                        ['id' => 'consult', 'name' => 'Consultation start'],
                        ['id' => 'consult_checkin', 'name' => 'Consultation fee — at check-in'],
                    ],
                    'span' => 'half',
                    'hint' => 'Optional — the one item billed automatically at this event (B9.2)'],
            ],
            'importColumns' => 'code, name, category, billing_trigger, description, display_order, active, facilities',
        ];
    }
}
